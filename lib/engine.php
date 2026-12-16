<?php
/**
 * The daily job: MobileSentrix -> Shopify.
 *
 * Phases (resumable, a few minutes per cron run):
 *   cats     - load the MobileSentrix category tree (full runs only)
 *   scan     - parts & accessories, then pre-owned devices: create (full runs) / update price, cost, stock
 *   missing  - products MobileSentrix no longer lists are set to 0 stock
 *   tidy     - every product changed since last time, from any source: categories, LCD make,
 *              condition, image alt text, SEO title/description/content, clean short URL
 *   publish  - drafts that are in stock, priced and categorised go live
 */

final class C4P_Engine {
	const ORG_VERSION = '2026-12-16-section-pictures';


	private $cfg;
	private $dir;
	/** @var C4P_MobileSentrix */
	private $ms;
	/** @var C4P_Shopify */
	private $sh;
	/** @var C4P_Rules */
	private $rules;

	private $state = array();
	private $map   = array();
	private $tree  = null;
	private $dirty_map = false;
	private $qty_queue = array();
	private $deadline  = 0;
	private $current_ptype = '';

	public function __construct( array $cfg, $data_dir, $ms = null, $sh = null ) {
		$this->cfg   = $cfg;
		$this->dir   = $data_dir;
		$this->ms    = $ms ? $ms : new C4P_MobileSentrix( $cfg, $data_dir );
		$this->sh    = $sh ? $sh : new C4P_Shopify( $cfg, $data_dir );
		$this->rules = new C4P_Rules( $cfg );
		$this->state = $this->read_json( 'state.json' );
		$this->map   = $this->read_json( 'map.json' );
	}

	/* ================= storage & log ================= */

	private function read_json( $name ) {
		$f = $this->dir . '/' . $name;
		if ( ! is_file( $f ) ) {
			return array();
		}
		$d = json_decode( (string) file_get_contents( $f ), true );
		return is_array( $d ) ? $d : array();
	}

	private function write_json( $name, $data ) {
		$f   = $this->dir . '/' . $name;
		$tmp = $f . '.tmp';
		file_put_contents( $tmp, json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), LOCK_EX );
		rename( $tmp, $f );
	}

	private function save() {
		$this->flush_qty();
		$this->write_json( 'state.json', $this->state );
		if ( $this->dirty_map ) {
			$this->write_json( 'map.json', $this->map );
			$this->dirty_map = false;
		}
	}

	public function log( $msg ) {
		$line = gmdate( 'Y-m-d H:i:s' ) . ' UTC ' . $msg . "\n";
		file_put_contents( $this->dir . '/log.txt', $line, FILE_APPEND | LOCK_EX );
		if ( PHP_SAPI === 'cli' ) {
			echo $line; // phpcs:ignore
		}
	}

	private function trim_log() {
		$f = $this->dir . '/log.txt';
		if ( is_file( $f ) && filesize( $f ) > 2000000 ) {
			$lines = file( $f );
			file_put_contents( $f, implode( '', array_slice( $lines, -4000 ) ), LOCK_EX );
		}
	}

	private function time_left() {
		return time() < $this->deadline;
	}

	/* ================= entry point ================= */

	/** Called by cron every few minutes. $force: 'full' | 'light' | '' */
	public function run( $force = '' ) {
		$lock = fopen( $this->dir . '/lock', 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			$this->log( 'Another run is still working - skipped.' );
			return;
		}
		$this->deadline = time() + max( 30, (int) $this->cfg['max_seconds'] );
		try {
			$this->trim_log();
			// A file data/organise.request (uploaded on GitHub) asks the next run to tidy names, links and the menu.
			if ( is_file( $this->dir . '/organise.request' ) ) {
				@unlink( $this->dir . '/organise.request' ); // phpcs:ignore
				if ( empty( $this->state['org'] ) ) {
					$force = 'organise';
				}
			}
			// When the menu/name rules change (new version below), the next run rebuilds them by itself.
			if ( empty( $this->state['org'] ) && ( isset( $this->state['org_version'] ) ? $this->state['org_version'] : '' ) !== self::ORG_VERSION ) {
				$this->state['org_version'] = self::ORG_VERSION;
				$force                      = 'organise';
			}
			if ( 'organise' === $force ) {
				$this->state['org'] = array( 'stage' => 'menu', 'pos' => 0, 'renamed' => 0, 'linked' => 0 );
				$this->log( 'Started tidying the shop: clean collection names, model links and the menu.' );
			}
			if ( ! empty( $this->state['org'] ) ) {
				$this->setup();
				while ( $this->time_left() && ! empty( $this->state['org'] ) ) {
					$this->step_organise();
					$this->save();
				}
			}
			$this->maybe_start( 'organise' === $force ? '' : $force );
			$job = isset( $this->state['job'] ) ? $this->state['job'] : null;
			if ( ! $job || 'running' !== $job['state'] ) {
				return;
			}
			$this->setup();
			while ( $this->time_left() && 'running' === $this->state['job']['state'] ) {
				$phase = $this->state['job']['phase'];
				switch ( $phase ) {
					case 'cats':
						$this->step_cats();
						break;
					case 'scan':
						$this->step_scan();
						break;
					case 'missing':
						$this->step_missing();
						break;
					case 'tidy':
						$this->step_tidy();
						break;
					case 'publish':
						$this->step_publish();
						break;
					case 'collections':
						$this->step_collections();
						break;
					default:
						$this->finish();
				}
				$this->save();
			}
		} catch ( Throwable $e ) {
			$this->log( 'Error: ' . $e->getMessage() );
			if ( isset( $this->state['job'] ) ) {
				$this->state['job']['errors'] = (int) ( isset( $this->state['job']['errors'] ) ? $this->state['job']['errors'] : 0 ) + 1;
				if ( $this->state['job']['errors'] >= 8 ) {
					$this->state['job']['state'] = 'failed';
					$this->log( 'Stopped after repeated errors. It will try again at the next daily run (or run: php sync.php full).' );
				}
			}
		}
		$this->save();
		flock( $lock, LOCK_UN );
		fclose( $lock );
	}

	private function now_local() {
		return new DateTimeImmutable( 'now', new DateTimeZone( $this->cfg['timezone'] ) );
	}

	private function maybe_start( $force ) {
		$job = isset( $this->state['job'] ) ? $this->state['job'] : null;
		if ( $job && 'running' === $job['state'] ) {
			return;
		}
		$now   = $this->now_local();
		$today = $now->format( 'Y-m-d' );
		if ( '' === $force ) {
			if ( isset( $this->state['last_daily'] ) && $this->state['last_daily'] === $today ) {
				return;
			}
			if ( (int) $now->format( 'G' ) < (int) $this->cfg['daily_hour'] ) {
				return;
			}
		}
		$full = 'full' === $force || ( 'light' !== $force && ( empty( $this->cfg['weekly_full'] ) || '0' === $now->format( 'w' ) ) );
		$phases = array( 'scan', 'missing', 'tidy', 'publish' );
		if ( $full || ! is_file( $this->dir . '/cats.json' ) ) {
			array_unshift( $phases, 'cats' );
		}
		if ( $full ) {
			$phases[] = 'collections'; // weekly: hide empty collections, show ones that have products again
		}
		$this->state['last_daily'] = $today;
		$this->state['job']        = array(
			'state'   => 'running',
			'full'    => $full,
			'create'  => $full && ! empty( $this->cfg['discover_new'] ),
			'phases'  => $phases,
			'phase'   => $phases[0],
			'started' => time(),
			'page'    => 1,
			'pages'   => 0,
			'ptype'   => '',
			'seen'    => 0,
			'cursor'  => null,
			'queue'   => array(),
			'errors'  => 0,
			'stats'   => array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'error' => 0, 'missing' => 0, 'tidied' => 0, 'published' => 0 ),
		);
		$this->log( 'Started ' . ( $full ? 'full run (new products, photos, stock and prices)' : 'light run (stock and prices only; new products are added on Sundays)' ) . '.' );
	}

	private function next_phase() {
		$j   = &$this->state['job'];
		if ( 'collections' === $j['phase'] && empty( $this->state['org'] ) ) {
			$this->state['org'] = array( 'stage' => 'menu', 'pos' => 0, 'renamed' => 0, 'linked' => 0 ); // weekly: names, links, menu
		}
		$i   = array_search( $j['phase'], $j['phases'], true );
		$nxt = ( false !== $i && isset( $j['phases'][ $i + 1 ] ) ) ? $j['phases'][ $i + 1 ] : 'done';
		if ( 'done' === $nxt && ! empty( $j['full'] ) && ! in_array( 'collections', $j['phases'], true ) ) {
			$j['phases'][] = 'collections'; // jobs started before this step existed
			$nxt           = 'collections';
		}
		$j['phase']  = $nxt;
		$j['page']   = 1;
		$j['pages']  = 0;
		$j['cursor'] = null;
		$j['errors'] = 0;
	}

	private function finish() {
		$j          = &$this->state['job'];
		$j['state'] = 'done';
		$j['ended'] = time();
		$s          = $j['stats'];
		$this->log( sprintf( 'Finished: %d created, %d updated, %d unchanged/skipped, %d errors, %d no longer listed (stock 0), %d tidied, %d published.', $s['created'], $s['updated'], $s['skipped'], $s['error'], $s['missing'], $s['tidied'], $s['published'] ) );
	}

	/** Store location + Online Store sales channel. */
	private function setup() {
		if ( empty( $this->state['location_id'] ) ) {
			$d = $this->sh->gql( '{ locations(first: 5, query: "active:true") { nodes { id name } } }' );
			if ( empty( $d['locations']['nodes'][0]['id'] ) ) {
				throw new RuntimeException( 'No active stock location found in Shopify.' );
			}
			$this->state['location_id'] = $d['locations']['nodes'][0]['id'];
			$this->log( 'Stock location: ' . $d['locations']['nodes'][0]['name'] );
		}
		if ( ! array_key_exists( 'publication_id', $this->state ) ) {
			$d   = $this->sh->gql( '{ publications(first: 20) { nodes { id name } } }' );
			$pub = null;
			foreach ( (array) $d['publications']['nodes'] as $p ) {
				if ( 'online store' === strtolower( $p['name'] ) ) {
					$pub = $p['id'];
				}
			}
			$this->state['publication_id'] = $pub;
		}
	}

	private function publish_online( $gid ) {
		if ( empty( $this->state['publication_id'] ) ) {
			return;
		}
		$d = $this->sh->gql(
			'mutation($id: ID!, $input: [PublicationInput!]!) { publishablePublish(id: $id, input: $input) { userErrors { field message } } }',
			array( 'id' => $gid, 'input' => array( array( 'publicationId' => $this->state['publication_id'] ) ) )
		);
		C4P_Shopify::check( $d['publishablePublish'], 'Publish to Online Store' );
	}

	/* ================= categories ================= */

	private function tree() {
		if ( null === $this->tree ) {
			$this->tree = $this->read_json( 'cats.json' );
		}
		return $this->tree;
	}

	private function step_cats() {
		$j    = &$this->state['job'];
		$tree = isset( $j['tree'] ) ? $j['tree'] : array();
		if ( empty( $j['cats_init'] ) ) {
			$res = $this->ms->get( 'categories' );
			foreach ( (array) $res as $c ) {
				if ( isset( $c['entity_id'] ) ) {
					$tree[ (int) $c['entity_id'] ] = array( 'name' => (string) $c['name'], 'parent' => 0, 'level' => (int) ( isset( $c['level'] ) ? $c['level'] : 0 ) );
					if ( ! empty( $c['has_children'] ) ) {
						$j['queue'][] = (int) $c['entity_id'];
					}
				}
			}
			$j['cats_init'] = true;
		}
		while ( $j['queue'] && $this->time_left() ) {
			$parent = array_shift( $j['queue'] );
			try {
				$res = $this->ms->get( 'categories/' . (int) $parent );
			} catch ( Throwable $e ) {
				$this->log( 'Category ' . $parent . ': ' . $e->getMessage() );
				continue;
			}
			foreach ( (array) $res as $c ) {
				if ( ! isset( $c['entity_id'] ) || isset( $tree[ (int) $c['entity_id'] ] ) ) {
					continue;
				}
				$tree[ (int) $c['entity_id'] ] = array( 'name' => (string) $c['name'], 'parent' => (int) $parent, 'level' => (int) ( isset( $c['level'] ) ? $c['level'] : 0 ) );
				if ( ! empty( $c['has_children'] ) ) {
					$j['queue'][] = (int) $c['entity_id'];
				}
			}
		}
		$j['tree'] = $tree;
		if ( ! $j['queue'] ) {
			$this->write_json( 'cats.json', $tree );
			$this->tree = $tree;
			unset( $j['tree'], $j['cats_init'] );
			$this->log( 'Category tree loaded (' . count( $tree ) . ' MobileSentrix categories).' );
			$this->next_phase();
		}
	}

	/** Collection name for one MobileSentrix category, matching the website's category names. */
	private function cat_label( $id, $tree, $root_label, $depth, $parent_label ) {
		$name = trim( C4P_Rules::decode( $tree[ $id ]['name'] ) );
		if ( 1 === $depth ) {
			if ( 'Spare Parts' === $root_label && false === stripos( $name, 'part' ) ) {
				return $name . ' Spare Parts';
			}
			if ( 'Accessories' === $root_label && false === stripos( $name, 'accessor' ) ) {
				return $name . ' Accessories';
			}
			return $name;
		}
		// Names used in more than one place (e.g. "Back Covers") get their parent's name in front.
		if ( $this->name_count( $name ) > 1 ) {
			return $parent_label . ' ' . $name;
		}
		return $name;
	}

	private $name_counts = null;

	private function name_count( $name ) {
		if ( null === $this->name_counts ) {
			$this->name_counts = array();
			foreach ( $this->tree() as $n ) {
				$k = strtolower( trim( C4P_Rules::decode( $n['name'] ) ) );
				$this->name_counts[ $k ] = ( isset( $this->name_counts[ $k ] ) ? $this->name_counts[ $k ] : 0 ) + 1;
			}
		}
		$k = strtolower( $name );
		return isset( $this->name_counts[ $k ] ) ? $this->name_counts[ $k ] : 0;
	}

	/** Collection names (deepest last) for a product's MobileSentrix category ids. */
	private function ms_category_path( $ms_ids, $legacy = false ) {
		$tree = $this->tree();
		if ( ! $tree ) {
			return array();
		}
		$roots = array();
		foreach ( (array) $this->cfg['root_map'] as $k => $v ) {
			$roots[ (int) $k ] = $v;
		}
		if ( ! $legacy ) {
			// Other MobileSentrix top-level categories (Board Components, Tools & Supplies...) keep their own name.
			foreach ( $tree as $tid => $n ) {
				if ( 0 === (int) $n['parent'] && ! isset( $roots[ (int) $tid ] ) && ! preg_match( '/featured|new arrival|sale|clearance|shop by|brands?$/i', $n['name'] ) ) {
					$roots[ (int) $tid ] = trim( C4P_Rules::decode( $n['name'] ) );
				}
			}
		}
		$best = array();
		foreach ( (array) $ms_ids as $id ) {
			$id    = (int) $id;
			$chain = array();
			$cur   = $id;
			$guard = 0;
			while ( $cur && isset( $tree[ $cur ] ) && $guard++ < 20 ) {
				array_unshift( $chain, $cur );
				if ( isset( $roots[ $cur ] ) ) {
					break;
				}
				$cur = (int) $tree[ $cur ]['parent'];
			}
			if ( ! $chain || ! isset( $roots[ $chain[0] ] ) ) {
				continue; // not under a mapped top-level category
			}
			$labels = array( $roots[ $chain[0] ] );
			for ( $i = 1; $i < count( $chain ); $i++ ) {
				$labels[] = $this->cat_label( $chain[ $i ], $tree, $labels[0], $i, $labels[ $i - 1 ] );
			}
			if ( ! $legacy ) {
				$labels = C4P_Rules::regroup_others( $labels, array_map( function ( $cid ) use ( $tree ) { return trim( C4P_Rules::decode( $tree[ $cid ]['name'] ) ); }, $chain ) );
			}
			if ( count( $labels ) > count( $best ) ) {
				$best = $labels;
			}
		}
		return $best;
	}

	/** All category tags for a MobileSentrix product (category path, device brand + model, LCD make). */
	private function category_tags( $rec, $name, $is_device, $legacy = false ) {
		$path = $this->ms_category_path( isset( $rec['category_ids'] ) ? (array) $rec['category_ids'] : array(), $legacy );
		if ( ! $path ) {
			$path = $is_device ? C4P_Rules::device_category( $name ) : C4P_Rules::best_categories( $name );
		}
		$tags = $path;
		if ( $is_device ) {
			$dev   = C4P_Rules::device_category( $name );
			$brand = count( $dev ) > 1 ? $dev[1] : '';
			$tags  = array_merge( $tags, $dev );
			if ( ! empty( $rec['device_model_text'] ) && is_string( $rec['device_model_text'] ) ) {
				$model = C4P_Rules::device_model_tag( $rec['device_model_text'], $brand );
				if ( $model ) {
					$tags[] = $model;
				}
			}
		}
		$tags = array_merge( $tags, C4P_Rules::lcd_tags( $name ) );
		if ( ! $legacy ) {
			$tags = array_merge( $tags, C4P_Rules::model_tags( $name, $tags ) );
		}
		$tags = array_map(
			function ( $t ) {
				return trim( str_replace( ',', '', $t ) ); // Shopify tags cannot hold commas
			},
			$tags
		);
		return array_values( array_unique( array_filter( $tags ) ) );
	}

	/**
	 * One collection per category tag. Smart collections ("tag is X") fill themselves;
	 * a manual collection that already has the same name is used and products are added to it.
	 */
	private function ensure_collection( $title ) {
		if ( ! isset( $this->state['collections'] ) ) {
			$this->state['collections'] = array();
		}
		$key = strtolower( $title );
		if ( isset( $this->state['collections'][ $key ] ) ) {
			return $this->state['collections'][ $key ];
		}
		$d = $this->sh->gql(
			'query($q: String!) { collections(first: 10, query: $q) { nodes { id title handle ruleSet { rules { column } } } } }',
			array( 'q' => 'title:"' . str_replace( '"', '', $title ) . '"' )
		);
		foreach ( (array) $d['collections']['nodes'] as $c ) {
			if ( strtolower( C4P_Rules::decode( $c['title'] ) ) === $key ) {
				$info = array( 'id' => $c['id'], 'handle' => $c['handle'], 'manual' => empty( $c['ruleSet'] ) );
				$this->state['collections'][ $key ] = $info;
				return $info;
			}
		}
		$handle = C4P_Rules::slug( $title );
		$desc   = 'Buy ' . $title . ' at ' . $this->cfg['store_name'] . '. Phone and tablet parts and accessories, UK stock and fast delivery.';
		$input  = array(
			'title'  => $title,
			'handle' => $handle,
			'seo'    => array( 'title' => $title . ' | ' . $this->cfg['store_name'], 'description' => C4P_Rules::trim_to( $desc, 155 ) ),
		);
		// Same description as the website's category (compatible models etc.), when there is one.
		$wp = $this->wp_category_descriptions();
		if ( ! empty( $wp[ $key ] ) ) {
			$input['descriptionHtml'] = $wp[ $key ];
			$plain                    = C4P_Rules::plain( $wp[ $key ] );
			if ( strlen( $plain ) >= 40 ) {
				$input['seo']['description'] = C4P_Rules::trim_to( $plain, 155 );
			}
		}
		// Shopify allows 5,000 automatic collections; after that, manual collections (100,000 allowed) are used.
		$smart = (int) ( isset( $this->state['smart_count'] ) ? $this->state['smart_count'] : 0 ) < 4900;
		if ( $smart ) {
			$input['ruleSet'] = array(
				'appliedDisjunctively' => false,
				'rules'                => array( array( 'column' => 'TAG', 'relation' => 'EQUALS', 'condition' => $title ) ),
			);
		}
		$mut = 'mutation($input: CollectionInput!) { collectionCreate(input: $input) { collection { id handle } userErrors { field message } } }';
		$d   = $this->sh->gql( $mut, array( 'input' => $input ) );
		if ( $smart && ! empty( $d['collectionCreate']['userErrors'] ) && preg_match( '/limit|maximum number|cannot create more/i', json_encode( $d['collectionCreate']['userErrors'] ) ) ) {
			$this->state['smart_count'] = 99999; // automatic-collection limit reached: manual from now on
			$smart                      = false;
			unset( $input['ruleSet'] );
			$d = $this->sh->gql( $mut, array( 'input' => $input ) );
		}
		if ( ! empty( $d['collectionCreate']['userErrors'] ) && preg_match( '/handle.*taken|already been taken/i', json_encode( $d['collectionCreate']['userErrors'] ) ) ) {
			// A collection with this web address already exists: reuse it when it is the same name (e.g. sizes with an inch mark "),
			// otherwise create it with a slightly different web address.
			$ex   = $this->sh->gql( 'query($h: String!) { collectionByHandle(handle: $h) { id title handle ruleSet { rules { column } } } }', array( 'h' => $handle ) );
			$c    = isset( $ex['collectionByHandle'] ) ? $ex['collectionByHandle'] : null;
			if ( $c ) { // same web address = same category (its shop name may have been tidied)
				$info = array( 'id' => $c['id'], 'handle' => $c['handle'], 'manual' => empty( $c['ruleSet'] ) );
				$this->state['collections'][ $key ] = $info;
				return $info;
			}
			$input['handle'] = substr( $handle, 0, 240 ) . '-' . substr( md5( $title ), 0, 4 );
			$d               = $this->sh->gql( $mut, array( 'input' => $input ) );
		}
		C4P_Shopify::check( $d['collectionCreate'], 'Create collection ' . $title );
		$c = $d['collectionCreate']['collection'];
		$this->publish_online( $c['id'] );
		if ( $smart ) {
			$this->state['smart_count'] = (int) ( isset( $this->state['smart_count'] ) ? $this->state['smart_count'] : 0 ) + 1;
		}
		$info = array( 'id' => $c['id'], 'handle' => $c['handle'], 'manual' => ! $smart );
		$this->state['collections'][ $key ] = $info;
		$this->log( 'Created collection: ' . $title );
		return $info;
	}

	private $wp_desc = null;

	/**
	 * The website's category descriptions, keyed by collection name (same naming as the import file).
	 * Downloaded once from the WooCommerce public Store API while cables4phones.com is still online, then kept in data/.
	 */
	private function wp_category_descriptions() {
		if ( null !== $this->wp_desc ) {
			return $this->wp_desc;
		}
		$file = $this->dir . '/wp_categories.json';
		if ( is_file( $file ) ) {
			$this->wp_desc = $this->read_json( 'wp_categories.json' );
			return $this->wp_desc;
		}
		$this->wp_desc = array();
		if ( empty( $this->cfg['wp_categories_url'] ) || ! empty( $this->state['wp_cats_tried'] ) ) {
			return $this->wp_desc;
		}
		$this->state['wp_cats_tried'] = time();
		$cats                         = array();
		for ( $page = 1; $page <= 100; $page++ ) {
			list( $code, $body ) = C4P_Http::request( 'GET', $this->cfg['wp_categories_url'] . '?per_page=100&page=' . $page, array( 'Accept: application/json' ) );
			$rows                = json_decode( (string) $body, true );
			if ( $code < 200 || $code >= 300 || ! is_array( $rows ) || ! $rows ) {
				break;
			}
			$new = 0;
			foreach ( $rows as $r ) {
				if ( isset( $r['id'] ) && ! isset( $cats[ (int) $r['id'] ] ) ) {
					$cats[ (int) $r['id'] ] = $r;
					$new++;
				}
			}
			if ( ! $new || count( $rows ) < 100 ) {
				break;
			}
		}
		if ( ! $cats ) {
			$this->log( 'Could not download the website category descriptions (the website may be offline or blocking). Collections use a standard description.' );
			return $this->wp_desc;
		}
		// Collection names: the category name, or "<parent name> <name>" when the same name is used in several places (level 3 and below).
		$count = array();
		foreach ( $cats as $c ) {
			$k           = strtolower( trim( C4P_Rules::decode( $c['name'] ) ) );
			$count[ $k ] = ( isset( $count[ $k ] ) ? $count[ $k ] : 0 ) + 1;
		}
		$titles = array();
		$title  = function ( $id ) use ( &$title, &$titles, $cats, $count ) {
			if ( isset( $titles[ $id ] ) ) {
				return $titles[ $id ];
			}
			$c     = $cats[ $id ];
			$name  = trim( C4P_Rules::decode( $c['name'] ) );
			$depth = 0;
			$cur   = $c;
			while ( ! empty( $cur['parent'] ) && isset( $cats[ (int) $cur['parent'] ] ) && $depth < 15 ) {
				$depth++;
				$cur = $cats[ (int) $cur['parent'] ];
			}
			$t = $name;
			if ( $depth >= 2 && $count[ strtolower( $name ) ] > 1 ) {
				$t = $title( (int) $c['parent'] ) . ' ' . $name;
			}
			$titles[ $id ] = str_replace( ',', '', $t );
			return $titles[ $id ];
		};
		foreach ( $cats as $id => $c ) {
			$d = trim( (string) ( isset( $c['description'] ) ? $c['description'] : '' ) );
			if ( '' !== $d ) {
				$this->wp_desc[ strtolower( $title( $id ) ) ] = $d;
			}
		}
		$this->write_json( 'wp_categories.json', $this->wp_desc );
		$this->log( 'Saved ' . count( $this->wp_desc ) . ' website category descriptions for the collections.' );
		return $this->wp_desc;
	}

	/** Makes sure every tag has its collection; adds the product to any manual one. Returns the deepest collection. */
	private function attach_collections( $tags, $product_gid ) {
		$last = null;
		foreach ( $tags as $t ) {
			try {
				$c = $this->ensure_collection( $t );
			} catch ( Throwable $e ) {
				$this->log( 'Collection "' . $t . '" skipped: ' . substr( $e->getMessage(), 0, 160 ) );
				continue;
			}
			if ( $c['manual'] && $product_gid ) {
				$d = $this->sh->gql(
					'mutation($id: ID!, $p: [ID!]!) { collectionAddProducts(id: $id, productIds: $p) { userErrors { field message } } }',
					array( 'id' => $c['id'], 'p' => array( $product_gid ) )
				);
				if ( ! empty( $d['collectionAddProducts']['userErrors'] ) ) {
					$this->log( 'Could not add to collection ' . $t . ': ' . $d['collectionAddProducts']['userErrors'][0]['message'] );
				}
			}
			$last = array( 'title' => $t, 'handle' => $c['handle'] );
		}
		return $last;
	}

	/* ================= scan ================= */

	private function step_scan() {
		$j     = &$this->state['job'];
		$query = array( 'limit' => (int) $this->cfg['page_size'], 'page' => (int) $j['page'], 'pageinfo' => 1 );
		if ( $j['ptype'] ) {
			$query['product_type'] = $j['ptype'];
		}
		$res = $this->ms->get( 'products', $query );
		$this->current_ptype = $j['ptype'];
		list( $records, $info ) = C4P_MobileSentrix::split_records( $res );
		if ( $info && ! empty( $info['total_pages'] ) ) {
			$j['pages'] = (int) $info['total_pages'];
		}
		foreach ( $records as $rec ) {
			try {
				$r = $this->upsert( $rec, ! empty( $j['create'] ), ! $j['full'] );
			} catch ( Throwable $e ) {
				$r = 'error';
				$this->log( 'Product ' . ( isset( $rec['sku'] ) ? $rec['sku'] : '?' ) . ': ' . $e->getMessage() );
			}
			$j['stats'][ $r ]++;
			$j['seen']++;
		}
		$this->flush_qty();
		$j['page']++;
		if ( 0 === $j['page'] % 10 ) {
			$this->log( 'Page ' . ( $j['page'] - 1 ) . ( $j['pages'] ? ' of ' . $j['pages'] : '' ) . ( $j['ptype'] ? ' (pre-owned devices)' : '' ) . '.' );
		}
		$finished = ! $records || ( $j['pages'] && $j['page'] > $j['pages'] ) || ! $info || $j['page'] > 2000;
		if ( $finished ) {
			if ( '' === $j['ptype'] && ! empty( $this->cfg['include_devices'] ) ) {
				$this->log( 'Parts and accessories done (' . $j['seen'] . ' records). Now pre-owned devices.' );
				$j['ptype'] = 'devicesystem';
				$j['page']  = 1;
				$j['pages'] = 0;
				return;
			}
			if ( $j['full'] ) {
				$this->state['adopted'] = true;
			}
			$this->next_phase();
		}
	}

	private function is_device( $rec ) {
		return 'devicesystem' === $this->current_ptype || ( isset( $rec['product_type'] ) && 'devicesystem' === $rec['product_type'] );
	}

	private function find_by_sku( $sku ) {
		$d = $this->sh->gql(
			'query($q: String!) { productVariants(first: 1, query: $q) { nodes { id price sku inventoryItem { id } product { id status } } } }',
			array( 'q' => 'sku:"' . str_replace( '"', '', $sku ) . '"' )
		);
		$n = isset( $d['productVariants']['nodes'][0] ) ? $d['productVariants']['nodes'][0] : null;
		if ( ! $n || $n['sku'] !== $sku ) {
			return null;
		}
		return array(
			'pid'    => $n['product']['id'],
			'vid'    => $n['id'],
			'iid'    => $n['inventoryItem']['id'],
			'sku'    => $sku,
			'price'  => $n['price'],
			'cost'   => null,
			'qty'    => null,
			'status' => $n['product']['status'],
			'img'    => 1,
		);
	}

	/** @return string created|updated|skipped|error */
	public function upsert( $rec, $allow_create, $light ) {
		$entity = isset( $rec['entity_id'] ) ? (string) $rec['entity_id'] : '';
		$sku    = ! empty( $rec['new_sku'] ) ? (string) $rec['new_sku'] : ( isset( $rec['sku'] ) ? (string) $rec['sku'] : '' );
		if ( '' === $entity || '' === $sku ) {
			return 'skipped';
		}
		$entry = isset( $this->map[ $entity ] ) ? $this->map[ $entity ] : null;
		if ( ! $entry && ( ! $allow_create || $this->rules->is_disabled( $rec ) ) && ! empty( $this->state['adopted'] ) ) {
			return 'skipped'; // after the first full run, unlinked items are only looked up when they could be added
		}
		if ( ! $entry ) {
			$entry = $this->find_by_sku( $sku );
			if ( $entry ) {
				$this->map[ $entity ] = $entry;
				$this->dirty_map      = true;
			}
		}
		$disabled = $this->rules->is_disabled( $rec );
		if ( ! $entry ) {
			if ( ! $allow_create || $disabled ) {
				return 'skipped';
			}
			return $this->create( $rec, $entity, $sku );
		}

		$price   = $this->rules->compute_price( $rec );
		$cost    = $this->rules->source_cost( $rec );
		$qty     = $this->rules->stock_qty( $rec );
		$changed = false;

		$var = array( 'id' => $entry['vid'] );
		if ( null !== $price && (string) $entry['price'] !== (string) $price ) {
			$var['price'] = $price;
		}
		if ( $cost > 0 && (string) $entry['cost'] !== number_format( $cost, 2, '.', '' ) ) {
			$var['inventoryItem'] = array( 'cost' => number_format( $cost, 2, '.', '' ) );
		}
		if ( count( $var ) > 1 ) {
			$d = $this->sh->gql(
				'mutation($p: ID!, $v: [ProductVariantsBulkInput!]!) { productVariantsBulkUpdate(productId: $p, variants: $v) { userErrors { field message } } }',
				array( 'p' => $entry['pid'], 'v' => array( $var ) )
			);
			try {
				C4P_Shopify::check( $d['productVariantsBulkUpdate'], 'Price update' );
			} catch ( RuntimeException $e ) {
				if ( false !== stripos( $e->getMessage(), 'not exist' ) ) {
					unset( $this->map[ $entity ] ); // deleted in Shopify: forget it (re-created on the next full run)
					$this->dirty_map = true;
					return 'skipped';
				}
				throw $e;
			}
			if ( isset( $var['price'] ) ) {
				$entry['price'] = $price;
			}
			if ( isset( $var['inventoryItem'] ) ) {
				$entry['cost'] = number_format( $cost, 2, '.', '' );
			}
			$changed = true;
		}
		if ( null !== $qty && (int) $entry['qty'] !== $qty || ( null !== $qty && null === $entry['qty'] ) ) {
			$this->qty_queue[] = array( 'inventoryItemId' => $entry['iid'], 'locationId' => $this->state['location_id'], 'quantity' => $qty );
			$entry['qty']      = $qty;
			$changed           = true;
		}
		if ( ! $light && ! empty( $this->cfg['import_images'] ) && empty( $entry['img'] ) && ! empty( $rec['image_url'] ) && false === stripos( $rec['image_url'], 'placeholder' ) ) {
			$name = C4P_Rules::decode( isset( $rec['name'] ) ? $rec['name'] : $sku );
			$d    = $this->sh->gql(
				'mutation($p: ProductUpdateInput!, $m: [CreateMediaInput!]) { productUpdate(product: $p, media: $m) { userErrors { field message } } }',
				array(
					'p' => array( 'id' => $entry['pid'] ),
					'm' => array( array( 'originalSource' => C4P_Rules::full_image_url( $rec['image_url'] ), 'mediaContentType' => 'IMAGE', 'alt' => $name ) ),
				)
			);
			if ( empty( $d['productUpdate']['userErrors'] ) ) {
				$entry['img'] = 1;
				$changed      = true;
			}
		}
		// Category rules change over time: bring existing products' category tags up to date (only tags the sync set).
		$name_now = trim( preg_replace( '/\s+/u', ' ', C4P_Rules::decode( strip_tags( isset( $rec['name'] ) ? $rec['name'] : $sku ) ) ) );
		$new_tags = $this->category_tags( $rec, $name_now, $this->is_device( $rec ) );
		$old_tags = isset( $entry['tags'] ) ? (array) $entry['tags'] : $this->category_tags( $rec, $name_now, $this->is_device( $rec ), true );
		$add      = array_values( array_diff( $new_tags, $old_tags ) );
		$remove   = array_values( array_diff( $old_tags, $new_tags ) );
		if ( $add || $remove ) {
			if ( $add ) {
				$d = $this->sh->gql( 'mutation($id: ID!, $t: [String!]!) { tagsAdd(id: $id, tags: $t) { userErrors { field message } } }', array( 'id' => $entry['pid'], 't' => $add ) );
				C4P_Shopify::check( $d['tagsAdd'], 'Add categories' );
				$this->attach_collections( $add, $entry['pid'] );
			}
			if ( $remove ) {
				$d = $this->sh->gql( 'mutation($id: ID!, $t: [String!]!) { tagsRemove(id: $id, tags: $t) { userErrors { field message } } }', array( 'id' => $entry['pid'], 't' => $remove ) );
				C4P_Shopify::check( $d['tagsRemove'], 'Remove old categories' );
			}
			$changed = true;
		}
		$entry['tags']        = $new_tags;
		$entry['seen']        = time();
		$this->map[ $entity ] = $entry;
		$this->dirty_map      = true;
		return $changed ? 'updated' : 'skipped';
	}

	private function flush_qty() {
		while ( $this->qty_queue ) {
			$batch = array_splice( $this->qty_queue, 0, 200 );
			foreach ( $batch as $i => $row ) {
				$batch[ $i ]['changeFromQuantity'] = null; // MobileSentrix is the source of truth: set, don't compare
			}
			$d = $this->sh->gql(
				'mutation($input: InventorySetQuantitiesInput!, $key: String!) { inventorySetQuantities(input: $input) @idempotent(key: $key) { userErrors { field message } } }',
				array(
					'input' => array(
						'name'       => 'available',
						'reason'     => 'correction',
						'quantities' => $batch,
					),
					'key'   => bin2hex( random_bytes( 16 ) ),
				)
			);
			if ( ! empty( $d['inventorySetQuantities']['userErrors'] ) ) {
				$this->log( 'Stock update problem: ' . $d['inventorySetQuantities']['userErrors'][0]['message'] );
			}
		}
	}

	private function create( $rec, $entity, $sku ) {
		$name      = trim( preg_replace( '/\s+/u', ' ', C4P_Rules::decode( strip_tags( isset( $rec['name'] ) ? $rec['name'] : $sku ) ) ) );
		$is_device = $this->is_device( $rec );
		$tags      = $this->category_tags( $rec, $name, $is_device );
		$coll      = $this->attach_collections( $tags, null );
		$kw        = C4P_Rules::keyword( $name );
		$orig      = $this->rules->clean_text( ! empty( $rec['description'] ) ? $rec['description'] : ( isset( $rec['short_description'] ) ? $rec['short_description'] : '' ) );
		$blurb     = C4P_Rules::plain( ! empty( $rec['short_description'] ) ? $this->rules->clean_text( $rec['short_description'] ) : $orig );
		$price     = $this->rules->compute_price( $rec );
		$cost      = $this->rules->source_cost( $rec );
		$qty       = $this->rules->stock_qty( $rec );
		$details   = $this->rules->details( $rec, $is_device );

		$live   = 'publish' === $this->cfg['new_status'] || ( $qty > 0 && null !== $price && $tags );
		$inv    = array( 'tracked' => true );
		if ( $cost > 0 ) {
			$inv['cost'] = number_format( $cost, 2, '.', '' );
		}
		if ( ! empty( $rec['weight'] ) && (float) $rec['weight'] > 0 ) {
			$inv['measurement'] = array( 'weight' => array( 'unit' => $this->cfg['weight_unit'], 'value' => (float) $rec['weight'] ) );
		}
		$variant = array(
			'optionValues'        => array( array( 'optionName' => 'Title', 'name' => 'Default Title' ) ),
			'sku'                 => $sku,
			'price'               => null !== $price ? $price : '0.00',
			'inventoryPolicy'     => 'DENY',
			'inventoryItem'       => $inv,
			'inventoryQuantities' => array( array( 'locationId' => $this->state['location_id'], 'name' => 'available', 'quantity' => (int) $qty ) ),
		);
		$metafields = array();
		foreach ( $details as $k => $v ) {
			$metafields[] = array( 'namespace' => 'custom', 'key' => $k, 'type' => 'single_line_text_field', 'value' => (string) $v );
		}
		$metafields[] = array( 'namespace' => 'custom', 'key' => 'ms_entity_id', 'type' => 'single_line_text_field', 'value' => $entity );

		$input = array(
			'title'           => $name,
			'handle'          => C4P_Rules::handle( $name ),
			'descriptionHtml' => $this->rules->seo_description_html( $kw, $orig, $coll ? $coll['title'] : '', $coll ? $coll['handle'] : '' ),
			'vendor'          => ! empty( $details['brand'] ) ? $details['brand'] : $this->cfg['store_name'],
			'productType'     => $tags ? end( $tags ) : '',
			'status'          => $live ? 'ACTIVE' : 'DRAFT',
			'tags'            => $tags,
			'seo'             => array( 'title' => $this->rules->seo_title( $kw ), 'description' => $this->rules->seo_description( $kw, $blurb ) ),
			'metafields'      => $metafields,
			'productOptions'  => array( array( 'name' => 'Title', 'values' => array( array( 'name' => 'Default Title' ) ) ) ),
			'variants'        => array( $variant ),
		);
		$has_img = false;
		if ( ! empty( $this->cfg['import_images'] ) && ! empty( $rec['image_url'] ) && false === stripos( $rec['image_url'], 'placeholder' ) ) {
			$input['files'] = array( array( 'originalSource' => C4P_Rules::full_image_url( $rec['image_url'] ), 'alt' => $name, 'contentType' => 'IMAGE' ) );
			$has_img        = true;
		}
		$mutation = 'mutation($input: ProductSetInput!) { productSet(synchronous: true, input: $input) { product { id handle variants(first: 1) { nodes { id inventoryItem { id } } } } userErrors { field message } } }';
		$d        = $this->sh->gql( $mutation, array( 'input' => $input ) );
		if ( ! empty( $d['productSet']['userErrors'] ) && false !== stripos( json_encode( $d['productSet']['userErrors'] ), 'handle' ) ) {
			$input['handle'] = C4P_Rules::handle( $name ) . '-' . $entity; // address already used by another product
			$d               = $this->sh->gql( $mutation, array( 'input' => $input ) );
		}
		C4P_Shopify::check( $d['productSet'], 'Create ' . $sku );
		$p = $d['productSet']['product'];
		$this->publish_online( $p['id'] );
		$this->attach_collections( $tags, $p['id'] ); // manual collections need the product added
		$this->map[ $entity ] = array(
			'pid'    => $p['id'],
			'vid'    => $p['variants']['nodes'][0]['id'],
			'iid'    => $p['variants']['nodes'][0]['inventoryItem']['id'],
			'sku'    => $sku,
			'price'  => $variant['price'],
			'cost'   => isset( $inv['cost'] ) ? $inv['cost'] : null,
			'qty'    => (int) $qty,
			'status' => $input['status'],
			'img'    => $has_img ? 1 : 0,
			'tags'   => $tags,
			'seen'   => time(),
		);
		$this->dirty_map = true;
		return 'created';
	}

	/* ================= no longer listed ================= */

	private function step_missing() {
		$j = &$this->state['job'];
		if ( $j['seen'] > 0 ) {
			foreach ( $this->map as $entity => $e ) {
				if ( (int) ( isset( $e['seen'] ) ? $e['seen'] : 0 ) < (int) $j['started'] && 0 !== (int) $e['qty'] ) {
					$this->qty_queue[]           = array( 'inventoryItemId' => $e['iid'], 'locationId' => $this->state['location_id'], 'quantity' => 0 );
					$this->map[ $entity ]['qty'] = 0;
					$this->dirty_map             = true;
					$j['stats']['missing']++;
				}
			}
			$this->flush_qty();
		}
		$this->next_phase();
	}

	/* ================= tidy: products from any source ================= */

	private function step_tidy() {
		$j = &$this->state['job'];
		if ( empty( $this->cfg['tidy_all'] ) ) {
			$this->next_phase();
			return;
		}
		if ( ! isset( $j['tidy_from'] ) ) {
			$j['tidy_from'] = time();
		}
		$since = isset( $this->state['tidy_since'] ) ? (int) $this->state['tidy_since'] : 0;
		$q     = $since ? 'updated_at:>\'' . gmdate( 'Y-m-d\TH:i:s\Z', $since ) . '\'' : '';
		$d     = $this->sh->gql(
			'query($q: String, $after: String) { products(first: 40, query: $q, after: $after, sortKey: ID) {
				pageInfo { hasNextPage endCursor }
				nodes { id title handle status tags descriptionHtml productType
					seo { title description }
					condition: metafield(namespace: "custom", key: "condition") { value }
					media(first: 20) { nodes { id alt mediaContentType } } } } }',
			array( 'q' => $q, 'after' => $j['cursor'] )
		);
		foreach ( (array) $d['products']['nodes'] as $p ) {
			try {
				if ( $this->tidy_product( $p ) ) {
					$j['stats']['tidied']++;
				}
			} catch ( Throwable $e ) {
				$this->log( 'Tidy ' . $p['title'] . ': ' . $e->getMessage() );
			}
		}
		if ( ! empty( $d['products']['pageInfo']['hasNextPage'] ) ) {
			$j['cursor'] = $d['products']['pageInfo']['endCursor'];
			return;
		}
		$this->state['tidy_since'] = (int) $j['tidy_from'] - 600;
		unset( $j['tidy_from'] );
		$this->next_phase();
	}

	/** Same tidy rules as the WordPress plugin. Returns true when something changed. */
	public function tidy_product( $p ) {
		$title  = trim( preg_replace( '/\s+/u', ' ', C4P_Rules::decode( $p['title'] ) ) );
		$tags   = (array) $p['tags'];
		$upd    = array( 'id' => $p['id'] );
		$add    = array();

		// 1. Category tags each get their collection (imported products carry the website's
		//    categories as tags); products with no category get one from their name.
		$cat_tags = array();
		foreach ( $tags as $t ) {
			if ( '' === trim( $t ) || '_' === $t[0] || false !== strpos( $t, ':' ) ) {
				continue; // system / app tags
			}
			$cat_tags[] = $t;
		}
		if ( $cat_tags ) {
			$this->attach_collections( $cat_tags, $p['id'] );
		} else {
			$add = C4P_Rules::best_categories( $title );
		}
		// 2. LCD screens + seals also in the make's LCD collection; parts and screens in their model's sub-collection.
		$add = array_merge( $add, C4P_Rules::lcd_tags( $title ) );
		$add = array_merge( $add, C4P_Rules::model_tags( $title, array_merge( $tags, $add ) ) );
		$add = array_values( array_diff( array_unique( $add ), $tags ) );
		$coll = null;
		if ( $add ) {
			$all          = array_values( array_unique( array_merge( $tags, $add ) ) );
			$upd['tags']  = $all;
			$coll         = $this->attach_collections( $add, $p['id'] );
			$tags         = $all;
		}
		if ( ! $coll ) {
			foreach ( array_reverse( $tags ) as $t ) {
				if ( isset( $this->state['collections'][ strtolower( $t ) ] ) ) {
					$coll = array( 'title' => $t, 'handle' => $this->state['collections'][ strtolower( $t ) ]['handle'] );
					break;
				}
			}
		}
		// 3. Clean title.
		if ( '' !== $title && $title !== $p['title'] ) {
			$upd['title'] = $title;
		}
		// 4. SEO title, description and page content (only ours; anything a person wrote is kept).
		$kw = C4P_Rules::keyword( $title );
		if ( '' !== $kw ) {
			$orig  = C4P_Rules::original_description( $p['descriptionHtml'] );
			$blurb = C4P_Rules::plain( $orig );
			if ( C4P_Rules::is_our_seo_title( $p['seo']['title'] ) ) {
				$st = $this->rules->seo_title( $kw );
				$sd = $this->rules->seo_description( $kw, $blurb );
				if ( $st !== $p['seo']['title'] || $sd !== $p['seo']['description'] ) {
					$upd['seo'] = array( 'title' => $st, 'description' => $sd );
				}
			} elseif ( '' === trim( (string) $p['seo']['description'] ) ) {
				$upd['seo'] = array( 'description' => C4P_Rules::trim_to( 'Buy ' . $kw . ' at ' . $this->cfg['store_name'] . '. UK stock, fast delivery and great value.', 155 ) );
			}
			$html = $this->rules->seo_description_html( $kw, $p['descriptionHtml'], $coll ? $coll['title'] : '', $coll ? $coll['handle'] : '' );
			if ( $html !== $p['descriptionHtml'] ) {
				$upd['descriptionHtml'] = $html;
			}
			// 5. Short, clean web address that starts with the keyword (old address redirects).
			$base = C4P_Rules::handle( $title );
			if ( '' !== $base && ( ! C4P_Rules::slug_ok( $p['handle'] ) || 0 !== strpos( $p['handle'], $base ) ) ) {
				$upd['handle']            = $base;
				$upd['redirectNewHandle'] = true;
			}
		}
		$changed = false;
		if ( count( $upd ) > 1 ) {
			$mut = 'mutation($p: ProductUpdateInput!) { productUpdate(product: $p) { userErrors { field message } } }';
			$d   = $this->sh->gql( $mut, array( 'p' => $upd ) );
			if ( ! empty( $d['productUpdate']['userErrors'] ) && isset( $upd['handle'] ) ) {
				$upd['handle'] = $base . '-' . substr( preg_replace( '/\D/', '', $p['id'] ), -6 );
				$d             = $this->sh->gql( $mut, array( 'p' => $upd ) );
			}
			C4P_Shopify::check( $d['productUpdate'], 'Tidy' );
			$changed = true;
		}
		// 6. Condition (New unless the name says used / refurbished / graded).
		if ( empty( $p['condition']['value'] ) ) {
			$label = C4P_Rules::condition_label( $title, '', in_array( 'Pre-Owned Devices', $tags, true ) );
			$d     = $this->sh->gql(
				'mutation($m: [MetafieldsSetInput!]!) { metafieldsSet(metafields: $m) { userErrors { field message } } }',
				array( 'm' => array( array( 'ownerId' => $p['id'], 'namespace' => 'custom', 'key' => 'condition', 'type' => 'single_line_text_field', 'value' => $label ) ) )
			);
			C4P_Shopify::check( $d['metafieldsSet'], 'Condition' );
			$changed = true;
		}
		// 7. Image alt text: product name (later photos "- view 2", "- view 3").
		$files = array();
		$i     = 0;
		foreach ( (array) $p['media']['nodes'] as $m ) {
			if ( 'IMAGE' !== $m['mediaContentType'] ) {
				continue;
			}
			if ( '' === trim( (string) $m['alt'] ) ) {
				$files[] = array( 'id' => $m['id'], 'alt' => $i ? $title . ' - view ' . ( $i + 1 ) : $title );
			}
			$i++;
		}
		if ( $files ) {
			$d = $this->sh->gql(
				'mutation($f: [FileUpdateInput!]!) { fileUpdate(files: $f) { userErrors { field message } } }',
				array( 'f' => $files )
			);
			if ( empty( $d['fileUpdate']['userErrors'] ) ) {
				$changed = true;
			}
		}
		return $changed;
	}

	/* ================= publish drafts that are ready ================= */

	private function step_publish() {
		$j = &$this->state['job'];
		$d = $this->sh->gql(
			'query($after: String) { products(first: 50, query: "status:draft", after: $after, sortKey: ID) {
				pageInfo { hasNextPage endCursor }
				nodes { id title tags totalInventory variants(first: 1) { nodes { price } } } } }',
			array( 'after' => $j['cursor'] )
		);
		foreach ( (array) $d['products']['nodes'] as $p ) {
			$price = isset( $p['variants']['nodes'][0]['price'] ) ? (float) $p['variants']['nodes'][0]['price'] : 0;
			if ( (int) $p['totalInventory'] <= 0 || $price <= 0 || ! $p['tags'] ) {
				continue; // no photo is fine; out of stock, no price or no category stays a draft
			}
			$u = $this->sh->gql(
				'mutation($p: ProductUpdateInput!) { productUpdate(product: $p) { userErrors { field message } } }',
				array( 'p' => array( 'id' => $p['id'], 'status' => 'ACTIVE' ) )
			);
			if ( empty( $u['productUpdate']['userErrors'] ) ) {
				$this->publish_online( $p['id'] );
				$j['stats']['published']++;
				foreach ( $this->map as $k => $e ) {
					if ( $e['pid'] === $p['id'] ) {
						$this->map[ $k ]['status'] = 'ACTIVE';
						$this->dirty_map           = true;
						break;
					}
				}
			}
		}
		if ( ! empty( $d['products']['pageInfo']['hasNextPage'] ) ) {
			$j['cursor'] = $d['products']['pageInfo']['endCursor'];
			return;
		}
		$this->next_phase();
	}

	/* ================= hide empty collections ================= */

	/** Collections the sync made with no products are taken off the online store; they come back when they get products. */
	private function step_collections() {
		$j   = &$this->state['job'];
		$all = array_values( isset( $this->state['collections'] ) ? $this->state['collections'] : array() );
		$pos = (int) ( isset( $j['cpos'] ) ? $j['cpos'] : 0 );
		if ( empty( $this->state['publication_id'] ) || $pos >= count( $all ) ) {
			if ( isset( $j['hidden'] ) ) {
				$this->log( 'Collections checked: ' . (int) $j['hidden'] . ' empty ones hidden, ' . (int) $j['shown'] . ' shown again.' );
			}
			unset( $j['cpos'], $j['hidden'], $j['shown'] );
			$this->next_phase();
			return;
		}
		$batch = array_slice( $all, $pos, 100 );
		$d     = $this->sh->gql(
			'query($ids: [ID!]!, $pub: ID!) { nodes(ids: $ids) { ... on Collection { id productsCount { count } publishedOnPublication(publicationId: $pub) } } }',
			array( 'ids' => array_column( $batch, 'id' ), 'pub' => $this->state['publication_id'] )
		);
		foreach ( (array) $d['nodes'] as $c ) {
			if ( empty( $c['id'] ) ) {
				continue;
			}
			$count = (int) $c['productsCount']['count'];
			if ( 0 === $count && $c['publishedOnPublication'] ) {
				$u = $this->sh->gql(
					'mutation($id: ID!, $input: [PublicationInput!]!) { publishableUnpublish(id: $id, input: $input) { userErrors { field message } } }',
					array( 'id' => $c['id'], 'input' => array( array( 'publicationId' => $this->state['publication_id'] ) ) )
				);
				if ( empty( $u['publishableUnpublish']['userErrors'] ) ) {
					$j['hidden'] = (int) ( isset( $j['hidden'] ) ? $j['hidden'] : 0 ) + 1;
				}
			} elseif ( $count > 0 && ! $c['publishedOnPublication'] ) {
				$this->publish_online( $c['id'] );
				$j['shown'] = (int) ( isset( $j['shown'] ) ? $j['shown'] : 0 ) + 1;
			}
		}
		$j['cpos'] = $pos + count( $batch );
	}

	/* ================= shop tidy: clean names, model links, menu ================= */

	private $org_plan = null;

	private function org_plan() {
		if ( null !== $this->org_plan ) {
			return $this->org_plan;
		}
		$sets = array();
		foreach ( $this->map as $e ) {
			if ( ! empty( $e['tags'] ) && ( ! isset( $e['status'] ) || 'ARCHIVED' !== $e['status'] ) ) {
				$sets[] = $e['tags'];
			}
		}
		list( $parents, $count, $names ) = C4P_Rules::tag_tree( $sets );
		$disp = C4P_Rules::display_names( $names, $parents, $count );
		$kids = array();
		foreach ( $parents as $k => $p ) {
			if ( ! C4P_Rules::is_junk_tag( $k ) && isset( $this->state['collections'][ $k ] ) ) {
				$kids[ $p ][] = $k;
			}
		}
		$this->org_plan = compact( 'parents', 'count', 'names', 'disp', 'kids' );
		return $this->org_plan;
	}

	private function links_html( $key ) {
		$pl = $this->org_plan();
		if ( empty( $pl['kids'][ $key ] ) ) {
			return '';
		}
		$list = $pl['kids'][ $key ];
		usort( $list, function ( $a, $b ) use ( $pl ) { return strnatcasecmp( $pl['disp'][ $a ], $pl['disp'][ $b ] ); } );
		$li = array();
		foreach ( array_slice( $list, 0, 250 ) as $k ) {
			$li[] = '<li><a href="/collections/' . $this->state['collections'][ $k ]['handle'] . '">' . htmlspecialchars( $pl['disp'][ $k ], ENT_QUOTES ) . '</a></li>';
		}
		return '<!--c4p-links--><div class="c4p-subcats"><h3>Shop by model / range</h3><ul style="columns:2 220px;list-style:none;padding:0">' . implode( '', $li ) . '</ul></div><!--/c4p-links-->';
	}

	private function step_organise() {
		$o = &$this->state['org'];
		if ( 'rename' === $o['stage'] ) {
			$pl    = $this->org_plan();
			$all   = array_keys( isset( $this->state['collections'] ) ? $this->state['collections'] : array() );
			$batch = array_slice( $all, (int) $o['pos'], 50 );
			if ( ! $batch ) {
				$this->log( 'Collections tidied: ' . (int) $o['renamed'] . ' renamed, ' . (int) $o['linked'] . ' given model/range links, ' . (int) ( isset( $o['pictured'] ) ? $o['pictured'] : 0 ) . ' given a picture.' );
				unset( $this->state['org'] );
				return;
			}
			$ids = array();
			foreach ( $batch as $k ) {
				$ids[] = $this->state['collections'][ $k ]['id'];
			}
			$d = $this->sh->gql(
				'query($ids: [ID!]!) { nodes(ids: $ids) { ... on Collection { id title descriptionHtml seo { title } image { url } products(first: 5) { nodes { featuredMedia { preview { image { url } } } } } } } }',
				array( 'ids' => $ids )
			);
			$byid = array();
			foreach ( (array) $d['nodes'] as $n ) {
				if ( ! empty( $n['id'] ) ) {
					$byid[ $n['id'] ] = $n;
				}
			}
			foreach ( $batch as $k ) {
				$c = isset( $byid[ $this->state['collections'][ $k ]['id'] ] ) ? $byid[ $this->state['collections'][ $k ]['id'] ] : null;
				if ( ! $c || ! isset( $pl['disp'][ $k ] ) ) {
					continue;
				}
				$input = array( 'id' => $c['id'] );
				$title = $pl['disp'][ $k ];
				if ( $title !== C4P_Rules::decode( $c['title'] ) ) {
					$input['title'] = $title;
					if ( C4P_Rules::is_our_seo_title( isset( $c['seo']['title'] ) ? $c['seo']['title'] : '' ) ) {
						$input['seo'] = array( 'title' => $title . ' | ' . $this->cfg['store_name'] );
					}
				}
				// No picture of its own: use one of its products' photos (the theme shows a placeholder otherwise).
				if ( empty( $c['image']['url'] ) && ! empty( $c['products']['nodes'] ) && empty( $this->state['section_img'][ $this->state['collections'][ $k ]['handle'] ] ) ) {
					foreach ( $c['products']['nodes'] as $pn ) {
						if ( ! empty( $pn['featuredMedia']['preview']['image']['url'] ) ) {
							$input['image'] = array( 'src' => $pn['featuredMedia']['preview']['image']['url'], 'altText' => $title );
							break;
						}
					}
				}
				$html  = (string) $c['descriptionHtml'];
				$clean = trim( preg_replace( '/<!--c4p-links-->.*?<!--\/c4p-links-->/s', '', $html ) );
				$links = $this->links_html( $k );
				$new   = $links ? trim( $clean . "\n" . $links ) : $clean;
				if ( $new !== trim( $html ) ) {
					$input['descriptionHtml'] = $new;
				}
				if ( count( $input ) < 2 ) {
					continue;
				}
				try {
					$u = $this->sh->gql( 'mutation($input: CollectionInput!) { collectionUpdate(input: $input) { userErrors { field message } } }', array( 'input' => $input ) );
					C4P_Shopify::check( $u['collectionUpdate'], 'Update collection ' . $title );
					if ( isset( $input['title'] ) ) {
						$o['renamed']++;
					}
					if ( isset( $input['descriptionHtml'] ) && $links ) {
						$o['linked']++;
					}
					if ( isset( $input['image'] ) ) {
						$o['pictured'] = ( isset( $o['pictured'] ) ? $o['pictured'] : 0 ) + 1;
					}
				} catch ( Throwable $e ) {
					$this->log( 'Collection "' . $title . '" not tidied: ' . substr( $e->getMessage(), 0, 160 ) );
				}
			}
			$o['pos'] = (int) $o['pos'] + count( $batch );
			return;
		}
		if ( 'menu' === $o['stage'] ) {
			try {
				$this->build_menu();
			} catch ( Throwable $e ) {
				$msg = $e->getMessage();
				if ( preg_match( '/access|scope|permission|denied/i', $msg ) ) {
					$this->log( 'Menu not updated: the Shopify app needs the "online store navigation" permission (read/write_online_store_navigation). ' . substr( $msg, 0, 120 ) );
				} else {
					$this->log( 'Menu not updated: ' . substr( $msg, 0, 300 ) );
				}
			}
			$o['stage'] = 'rename'; // menu first (quick), then names, links and pictures
		}
	}

	/** The 7 main sections get the designed pictures kept in this repository (assets/sections/<handle>.jpg). */
	private function section_pictures( array $tree ) {
		$dir = dirname( __DIR__ ) . '/assets/sections/';
		foreach ( $tree as $r ) {
			$c = isset( $this->state['collections'][ $r['key'] ] ) ? $this->state['collections'][ $r['key'] ] : null;
			if ( ! $c || ! is_file( $dir . $c['handle'] . '.jpg' ) ) {
				continue;
			}
			$ver = md5_file( $dir . $c['handle'] . '.jpg' );
			if ( isset( $this->state['section_img'][ $c['handle'] ] ) && $this->state['section_img'][ $c['handle'] ] === $ver ) {
				continue;
			}
			try {
				$u = $this->sh->gql(
					'mutation($input: CollectionInput!) { collectionUpdate(input: $input) { userErrors { field message } } }',
					array( 'input' => array( 'id' => $c['id'], 'image' => array(
						'src'     => 'https://raw.githubusercontent.com/cables4phones/c4p-shopify-sync/main/assets/sections/' . $c['handle'] . '.jpg?v=' . substr( $ver, 0, 8 ),
						'altText' => 'Cables 4 Phones ' . $this->org_plan()['disp'][ $r['key'] ],
					) ) )
				);
				C4P_Shopify::check( $u['collectionUpdate'], 'Section picture ' . $c['handle'] );
				$this->state['section_img'][ $c['handle'] ] = $ver;
				$this->log( 'Section picture set: ' . $c['handle'] );
			} catch ( Throwable $e ) {
				$this->log( 'Section picture not set for ' . $c['handle'] . ': ' . substr( $e->getMessage(), 0, 160 ) );
			}
		}
	}

	private function build_menu() {
		$pl = $this->org_plan();
		// Collections that have products and are on the Online Store.
		$live = array();
		foreach ( $pl['count'] as $k => $n ) {
			$live[ $k ] = $n > 0 && isset( $this->state['collections'][ $k ] );
		}
		$col  = $this->state['collections'];
		$item = function ( $k, $children, $section = '', $parent = '' ) use ( $pl, $col ) {
			$title = $pl['disp'][ $k ];
			if ( '' !== $section ) {
				$title = C4P_Rules::short_label( $title, $pl['disp'][ $section ], '' !== $parent ? $pl['disp'][ $parent ] : '' );
			}
			return array( 'title' => $title, 'type' => 'COLLECTION', 'resourceId' => $col[ $k ]['id'], 'items' => $children );
		};
		$d = $this->sh->gql(
			'{ menus(first: 50) { nodes { id handle title items { id title type resourceId url tags items { id title type resourceId url tags items { id title type resourceId url tags } } } } } }'
		);
		$menu = null;
		foreach ( (array) $d['menus']['nodes'] as $m ) {
			if ( 'main-menu' === $m['handle'] ) {
				$menu = $m;
			}
		}
		if ( ! $menu ) {
			throw new RuntimeException( 'main menu not found' );
		}
		$keep_item = function ( $it ) use ( &$keep_item ) {
			$o = array( 'id' => $it['id'], 'title' => $it['title'], 'type' => $it['type'], 'items' => array_map( $keep_item, isset( $it['items'] ) ? (array) $it['items'] : array() ) );
			if ( ! empty( $it['resourceId'] ) ) {
				$o['resourceId'] = $it['resourceId'];
			} elseif ( ! empty( $it['url'] ) && 'HTTP' === $it['type'] ) {
				$o['url'] = $it['url'];
			}
			if ( ! empty( $it['tags'] ) ) {
				$o['tags'] = $it['tags'];
			}
			return $o;
		};
		foreach ( array( 30, 15, 8, 0 ) as $cap ) {
			$tree = C4P_Rules::menu_tree( $pl['parents'], $pl['count'], $pl['disp'], $live, 30 );
			$ours = array();
			$ids  = array();
			foreach ( $tree as $r ) {
				$l2 = array();
				foreach ( $r['children'] as $b ) {
					$l3 = array();
					foreach ( array_slice( $b['children'], 0, $cap ) as $c ) {
						$l3[] = $item( $c['key'], array(), $r['key'], $b['key'] );
					}
					$l2[] = $item( $b['key'], $l3, $r['key'] );
				}
				$ours[]                       = $item( $r['key'], $l2 );
				$ids[ $col[ $r['key'] ]['id'] ] = true;
			}
			// Keep the menu's other links (Home, Contact...): ours go after "Home".
			$before = array();
			$after  = array();
			foreach ( (array) $menu['items'] as $it ) {
				if ( ! empty( $it['resourceId'] ) && isset( $ids[ $it['resourceId'] ] ) ) {
					continue;
				}
				if ( 'FRONTPAGE' === $it['type'] && ! $after && ! $before ) {
					$before[] = $keep_item( $it );
				} else {
					$after[] = $keep_item( $it );
				}
			}
			$items = array_merge( $before, $ours, $after );
			$u     = $this->sh->gql(
				'mutation($id: ID!, $title: String!, $handle: String, $items: [MenuItemUpdateInput!]!) { menuUpdate(id: $id, title: $title, handle: $handle, items: $items) { menu { id } userErrors { field message } } }',
				array( 'id' => $menu['id'], 'title' => $menu['title'], 'handle' => $menu['handle'], 'items' => $items )
			);
			if ( empty( $u['menuUpdate']['userErrors'] ) ) {
				$n = 0;
				array_walk_recursive( $ours, function ( $v, $key ) use ( &$n ) { if ( 'resourceId' === $key ) { $n++; } } );
				$this->log( 'Main menu updated: ' . count( $ours ) . ' sections, ' . $n . ' links.' );
				$this->section_pictures( $tree );
				return;
			}
			$this->log( 'Menu with ' . $cap . ' ranges per brand refused (' . substr( json_encode( $u['menuUpdate']['userErrors'] ), 0, 200 ) . ') - trying a smaller one.' );
		}
		throw new RuntimeException( 'Shopify refused every menu size.' );
	}

	/* ================= status ================= */

	public function status() {
		$j   = isset( $this->state['job'] ) ? $this->state['job'] : null;
		$out = 'Products linked to MobileSentrix: ' . count( $this->map ) . "\n";
		if ( $j ) {
			$out .= 'Last job: ' . $j['state'] . ', phase ' . $j['phase'] . ', page ' . $j['page'] . ( $j['pages'] ? '/' . $j['pages'] : '' ) . ', started ' . gmdate( 'Y-m-d H:i', $j['started'] ) . " UTC\n";
			$out .= 'Stats: ' . json_encode( $j['stats'] ) . "\n";
		}
		return $out;
	}
}
