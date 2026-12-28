<?php
/**
 * The product rules, copied from the WordPress plugin "C4P MobileSentrix Sync" v1.17.0
 * and turned into Shopify terms (WordPress categories become Shopify tags + automatic collections).
 */

final class C4P_Rules {

	/** @var array */
	private $cfg;

	public function __construct( array $cfg ) {
		$this->cfg = $cfg;
	}

	/* ---------------- text helpers ---------------- */

	public static function decode( $s ) {
		return html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** WordPress sanitize_title() equivalent: lower case, accents removed, words joined by "-". */
	public static function slug( $s ) {
		$s = self::decode( strip_tags( (string) $s ) );
		if ( function_exists( 'iconv' ) ) {
			$t = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $s ); // phpcs:ignore
			if ( false !== $t ) {
				$s = $t;
			}
		}
		$s = strtolower( $s );
		$s = str_replace( array( '&', '+' ), array( ' ', ' ' ), $s );
		$s = preg_replace( '/[^a-z0-9]+/', '-', $s );
		return trim( $s, '-' );
	}

	public static function slug_ok( $slug ) {
		return '' !== $slug && ! ctype_digit( $slug ) && strlen( $slug ) <= 100 && (bool) preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug );
	}

	public static function trim_to( $text, $max ) {
		if ( mb_strlen( $text ) > $max ) {
			return rtrim( mb_substr( $text, 0, $max - 1 ) ) . "\xE2\x80\xA6";
		}
		return $text;
	}

	public static function plain( $html ) {
		$t = self::decode( strip_tags( (string) $html ) );
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	/** MobileSentrix text: {{store_name}} becomes our name, other {{...}} codes are removed, scripts stripped. */
	public function clean_text( $html ) {
		$html = (string) $html;
		$html = preg_replace( '/\{\{[^}]*store_name[^}]*\}\}/i', $this->cfg['store_name'], $html );
		$html = preg_replace( '/\{\{.*?\}\}/s', '', $html );
		$html = preg_replace( '#<(script|style|iframe)[^>]*>.*?</\1>#is', '', $html );
		$html = preg_replace( '/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $html );
		return trim( $html );
	}

	/* ---------------- prices ---------------- */

	public function source_cost( $rec ) {
		if ( isset( $rec['customer_price'] ) ) {
			return (float) $rec['customer_price'];
		}
		return isset( $rec['price'] ) ? (float) $rec['price'] : 0.0;
	}

	/** Selling price = cost + mark-up %. Returns "12.34" or null when MobileSentrix gives no price. */
	public function compute_price( $rec ) {
		$base = $this->source_cost( $rec );
		if ( $base <= 0 ) {
			return null;
		}
		$price = round( $base * ( 1 + ( (float) $this->cfg['markup_percent'] / 100 ) ), 2 );
		if ( '99' === (string) $this->cfg['price_ending'] ) {
			$price = floor( $price ) + 0.99;
		}
		return number_format( $price, 2, '.', '' );
	}

	public function stock_qty( $rec ) {
		if ( $this->is_disabled( $rec ) ) {
			return 0;
		}
		if ( ! array_key_exists( 'in_stock_qty', $rec ) ) {
			return null;
		}
		return max( 0, (int) $rec['in_stock_qty'] - (int) $this->cfg['stock_buffer'] );
	}

	public function is_disabled( $rec ) {
		$status = isset( $rec['status'] ) ? strtolower( (string) $rec['status'] ) : '1';
		$off    = in_array( $status, array( '2', '0', 'disabled' ), true );
		$eol    = isset( $rec['end_of_life'] ) && '1' === (string) $rec['end_of_life'];
		return $off || $eol;
	}

	/* ---------------- condition, warranty, details ---------------- */

	public static function warranty_text( $code ) {
		$map = array(
			'7627' => 'No Warranty',
			'7630' => '30 Days',
			'7633' => '60 Days',
			'7636' => '90 Days',
			'7642' => '6 Months',
			'7648' => '1 Year',
			'7645' => 'Lifetime Warranty',
		);
		return isset( $map[ (string) $code ] ) ? $map[ (string) $code ] : '';
	}

	/** "New" unless MobileSentrix says a grade, or the name says used / pre-owned / refurbished / Grade A-D. */
	public static function condition_label( $name, $grade = '', $preowned = false ) {
		$grade = trim( (string) $grade );
		if ( '' !== $grade ) {
			return 'Used - ' . $grade;
		}
		if ( preg_match( '/refurb/i', $name ) ) {
			return 'Refurbished';
		}
		if ( $preowned || preg_match( '/\b(pre-?owned|used|second\s*hand|grade\s*[a-d])\b/i', $name ) ) {
			return 'Used';
		}
		return 'New';
	}

	/** Product details shown on the product page (Shopify metafields, namespace "custom"). */
	public function details( $rec, $is_device ) {
		$wanted = array(
			'brand'       => 'manufacturer_text',
			'model'       => 'model_text',
			'part_type'   => 'front_position_text',
			'device'      => 'device_model_text',
			'grade'       => 'device_grade_text',
			'colour'      => 'device_color_text',
			'storage'     => 'device_size_text',
			'carrier'     => 'device_carrier_text',
			'battery_mah' => 'battery_mah',
		);
		$out = array();
		foreach ( $wanted as $key => $src ) {
			if ( empty( $rec[ $src ] ) ) {
				continue;
			}
			$v = is_array( $rec[ $src ] ) ? implode( ' | ', array_map( 'strval', $rec[ $src ] ) ) : (string) $rec[ $src ];
			$v = trim( strip_tags( self::decode( $v ) ) );
			if ( '' !== $v ) {
				$out[ $key ] = mb_substr( $v, 0, 250 );
			}
		}
		$grade             = isset( $rec['device_grade_text'] ) && is_string( $rec['device_grade_text'] ) ? $rec['device_grade_text'] : '';
		$out['condition']  = self::condition_label( isset( $rec['name'] ) ? (string) $rec['name'] : '', $grade, $is_device );
		$w                 = isset( $rec['warranty_period'] ) ? self::warranty_text( $rec['warranty_period'] ) : '';
		if ( $w ) {
			$out['warranty'] = $w;
		}
		$out['seller'] = (string) $this->cfg['seller_name'];
		return $out;
	}

	public static function full_image_url( $url ) {
		return preg_replace( '#/(small_image|thumbnail)/#i', '/image/', (string) $url );
	}

	/* ---------------- categories (become tags + automatic collections) ---------------- */

	/** Pre-owned devices: brand category from the name. */
	public static function device_category( $name ) {
		$rules = array(
			'/ipad/i' => 'Apple iPad Tablets', '/iphone/i' => 'Apple iPhones', '/samsung|galaxy/i' => 'Samsung Phones & Tablets',
			'/google|pixel/i' => 'Google Phones & Tablets', '/huawei|honor/i' => 'Huawei Phones & Tablets', '/xiaomi|redmi|poco/i' => 'Xiaomi Phones & Tablets',
			'/motorola|moto /i' => 'Motorola Phones & Tablets', '/oneplus/i' => 'OnePlus Phones & Tablets', '/oppo/i' => 'Oppo Phones & Tablets',
			'/nokia/i' => 'Nokia Phones & Tablets', '/sony|xperia/i' => 'Sony Ericsson Phones & Tablets', '/zte/i' => 'ZTE Phones & Tablets',
			'/htc/i' => 'HTC Phones & Tablets', '/alcatel/i' => 'Alcatel Phones & Tablets', '/asus/i' => 'Asus Phones & Tablets',
			'/blackberry/i' => 'Blackberry Phones & Tablets', '/amazon|kindle|fire (hd|tablet)/i' => 'Amazon Tablets',
		);
		$name = preg_replace( '/^Pre-Owned Device\s*-\s*/i', '', (string) $name );
		foreach ( $rules as $re => $cat ) {
			if ( preg_match( $re, $name ) ) {
				return array( 'Pre-Owned Devices', $cat );
			}
		}
		return array( 'Pre-Owned Devices' );
	}

	/** Pre-owned model sub-category, e.g. "Samsung Galaxy S9" under "Samsung Phones & Tablets". */
	public static function device_model_tag( $device, $brand_cat ) {
		$dev = trim( preg_replace( '/\s+/u', ' ', preg_replace( '/\([^)]*\)/u', ' ', self::decode( (string) $device ) ) ) );
		$dev = trim( $dev, " -,;" );
		if ( '' === $dev ) {
			return '';
		}
		$prefix = '';
		if ( $brand_cat ) {
			$parts  = preg_split( '/\s+/', trim( $brand_cat ) );
			$prefix = ( $parts && ! in_array( strtolower( $parts[0] ), array( 'other', 'pre-owned' ), true ) ) ? $parts[0] : '';
		}
		$name = ( '' !== $prefix && 0 !== stripos( $dev, $prefix ) ) ? $prefix . ' ' . $dev : $dev;
		return strlen( $name ) > 80 ? '' : $name;
	}

	private static function brand_part_cat( $l ) {
		$map = array(
			'/apple|iphone|ipad|macbook|airpod/' => 'Apple Spare Parts',
			'/samsung|galaxy/'                   => 'Samsung Spare Parts',
			'/google|pixel/'                     => 'Google Spare Parts',
			'/huawei/'                           => 'Huawei Spare Parts',
			'/nokia/'                            => 'Nokia Spare Parts',
			'/sony|playstation|xperia/'          => 'Sony Spare Parts',
		);
		foreach ( $map as $re => $cat ) {
			if ( preg_match( $re, $l ) ) {
				return array( 'Spare Parts', $cat );
			}
		}
		return array( 'Spare Parts' );
	}

	/** Category from the product name, for products MobileSentrix gives no category for, and products from anywhere else. */
	public static function best_categories( $name ) {
		$l     = strtolower( self::decode( $name ) );
		$tools = 'Tools & Supplies';
		$elec  = 'Electronics & Gadgets';
		$rules = array(
			array( '/screw ?box/', array( $tools, 'ScrewBox Refills' ) ),
			array( '/charging port|charge port|dock connector|charger port|usb-c port/', 'PART' ),
			array( '/stencil|bumblebee|microscop|reball|jumper wire|pcb holder/', array( $tools, 'Microsoldering' ) ),
			array( '/solder|flux|lead-free|desolder|wick/', array( $tools, 'Soldering Supplies' ) ),
			array( '/jcid|programmer|unbind|\bchip\b|\bic\b|ampsentrix/', array( $tools, 'Programmers' ) ),
			array( '/tester|multimeter|detector|power supply|measur/', array( $tools, 'Testing Devices' ) ),
			array( '/screwdriver|wera|wiha|ifixit|tweezer|spudger|pry |opening|bit set|precision|x-acto|knife|scalpel|cutter|plier|kraftform|picofinish|wylie|isesamo|ithor|iflying|ineezy/', array( $tools, 'Essentials' ) ),
			array( '/tape|adhesive|acrylic|glue|brush|wipe|cleaning|alcohol|dusting|sponge|foam|tesa|kapton|thermal|paste|grease|molybdenum|sealant|sandpaper/', array( $tools, 'Supplies' ) ),
			array( '/\buv\b|curing|heater|laminat|separator|laser|inspection|polygon|station|fume|hot plate|vacuum|refurb|esd|anti-static/', array( $tools, 'Refurbishing' ) ),
			array( '/\blcd\b|\boled\b|digiti[sz]er/', 'PART' ),
			array( '/earpod|earphone|headphone|earbud|airpod/', array( $elec, 'Wireless Earbuds / AirPods & Headphones' ) ),
			array( '/desk mount|sit-stand|phone holder|tablet holder|stand\b|mount\b/', array( $elec, 'Phone / Tablet Holders Stand' ) ),
			array( '/wall adapter|charger plug|duckhead|2-prong|usb wall|mains/', 'PLUG' ),
			array( '/cable|usb-c to|usb-a to|micro usb|lightning lead/', 'CABLE' ),
			array( '/wireless charg|magsafe/', array( $elec, 'Wireless & MagSafe Chargers' ) ),
			array( '/power bank/', array( $elec, 'Power Bank / Portable Charger' ) ),
			array( '/car charger/', array( $elec, 'Car Charger' ) ),
			array( '/screen protector|tempered glass/', array( 'Accessories', 'Screen Protectors' ) ),
			array( '/\bcase\b|\bcover\b/', array( 'Accessories', 'Cases' ) ),
			array( '/pre-owned|^(apple )?(iphone|ipad)|galaxy (s|a|z|note|tab)\d?/', 'DEVICE' ),
			array( '/tool|blade|opener|gun|shovel|scissor|mold|iron tip|iron\b|disc\b|remov|disassembl|bracket|pad\b|storage|plate|washing|polish|caulk|scanner|syringe|dispens|repair/', array( $tools, 'OEM Service Tools' ) ),
		);
		foreach ( $rules as $rule ) {
			if ( ! preg_match( $rule[0], $l ) ) {
				continue;
			}
			$c = $rule[1];
			if ( 'PART' === $c ) {
				return self::brand_part_cat( $l );
			}
			if ( 'PLUG' === $c ) {
				return preg_match( '/apple|magsafe|lightning/', $l ) ? array( 'Accessories', 'Apple Accessories', 'Charger Plugs' ) : array( $elec, 'Mains House Charger Plug' );
			}
			if ( 'CABLE' === $c ) {
				return preg_match( '/apple|lightning/', $l ) ? array( 'Accessories', 'Apple Accessories', 'USB Charger Cables' ) : array( $elec, 'USB Charging Cables' );
			}
			if ( 'DEVICE' === $c ) {
				return self::device_category( $name );
			}
			return $c;
		}
		return array();
	}

	/* ---------------- LCD Assembly Screens & Digitisers ---------------- */

	const LCD_PARENT = 'LCD Assembly Screens & Digitisers';

	public static function is_lcd_part( $l ) {
		if ( preg_match( '/tool|machine|separator|laminat|remover|repair kit|programmer|tester|station|heater|stencil|case\b|protector/', $l ) ) {
			return false;
		}
		if ( preg_match( '/(lcd|oled|display|screen|digiti[sz]er)/', $l ) && preg_match( '/(assembly|assy|digiti[sz]er|lcd screen|oled screen|display screen)/', $l ) ) {
			return true;
		}
		return (bool) preg_match( '/(adhesive|seal|gasket|sticker|tape)/', $l ) && (bool) preg_match( '/(lcd|oled|screen|display|digiti[sz]er)/', $l );
	}

	public static function lcd_make( $name ) {
		$l    = strtolower( self::decode( $name ) );
		$part = $l;
		if ( preg_match( '/\bfor\s+(.+)$/', $l, $m ) ) {
			$part = $m[1];
		}
		$makes = array(
			'ipad' => 'IPAD', 'iphone' => 'IPHONE', 'ipod' => 'IPHONE', 'imac' => 'APPLEOTHER', 'macbook' => 'APPLEOTHER',
			'apple watch' => 'APPLEOTHER', 'samsung' => 'Samsung', 'galaxy' => 'Samsung', 'huawei' => 'Huawei', 'honor' => 'Honor',
			'nokia' => 'Nokia', 'motorola' => 'Motorola', 'moto ' => 'Motorola', 'droid' => 'Motorola', 'xiaomi' => 'Xiaomi',
			'redmi' => 'Xiaomi', 'poco' => 'Xiaomi', 'oppo' => 'Oppo', 'realme' => 'Realme', 'oneplus' => 'OnePlus',
			'google' => 'Google', 'pixel' => 'Google', 'sony' => 'Sony', 'xperia' => 'Sony', 'lg ' => 'LG', 'htc' => 'HTC',
			'zte' => 'ZTE', 'tcl' => 'TCL', 'alcatel' => 'Alcatel', 'vivo' => 'Vivo', 'asus' => 'Asus', 'lenovo' => 'Lenovo',
			'microsoft' => 'Microsoft', 'surface' => 'Microsoft', 'amazon' => 'Amazon', 'kindle' => 'Amazon', 'fire hd' => 'Amazon',
			'blackberry' => 'BlackBerry', 'nothing phone' => 'Nothing', 'fairphone' => 'Fairphone', 'tecno' => 'Tecno',
			'infinix' => 'Infinix', 'itel' => 'Itel', 'meizu' => 'Meizu', 'nintendo' => 'Nintendo', 'steam deck' => 'Valve',
			'garmin' => 'Garmin', 'fitbit' => 'Fitbit', 'boost mobile' => 'Boost Mobile', 'celero' => 'Boost Mobile',
			'zebra' => 'Zebra', 'honeywell' => 'Honeywell', 'datalogic' => 'Datalogic', 'sharp' => 'Sharp', 'kyocera' => 'Kyocera',
			'doogee' => 'Doogee', 'ulefone' => 'Ulefone', 'blackview' => 'Blackview', 'oukitel' => 'Oukitel', 'cat s' => 'CAT',
			'wiko' => 'Wiko', 'coolpad' => 'Coolpad', 'cricket' => 'Cricket', 'orbic' => 'Orbic', 'blu ' => 'BLU', 'sonim' => 'Sonim',
			'umidigi' => 'Umidigi', 'cubot' => 'Cubot', 'gionee' => 'Gionee', 'panasonic' => 'Panasonic', 'meta quest' => 'Meta',
			'oculus' => 'Meta', 'playstation' => 'Sony', 'psp' => 'Sony', 'gopro' => 'GoPro', 't-mobile' => 'T-Mobile',
			'revvl' => 'T-Mobile', 'at&t' => 'AT&T', 'watch series' => 'APPLEOTHER', 'watch ultra' => 'APPLEOTHER',
			'metro by' => 'Metro', 'verizon' => 'Verizon',
		);
		$best = null;
		$pos  = 9999;
		foreach ( $makes as $needle => $make ) {
			$p = strpos( $part . ' ', $needle );
			if ( false !== $p && $p < $pos ) {
				$pos  = $p;
				$best = $make;
			}
		}
		if ( ! $best && false !== strpos( $part, 'apple' ) ) {
			$best = 'IPHONE';
		}
		return $best;
	}

	/** LCD screens and their adhesive seals also go in "LCD Assembly Screens & Digitisers" > "<Make> LCD Assembly Screens & Digitisers". */
	public static function lcd_tags( $name ) {
		$l = strtolower( self::decode( $name ) );
		if ( ! self::is_lcd_part( $l ) ) {
			return array();
		}
		$make = self::lcd_make( $name );
		if ( ! $make ) {
			return array( self::LCD_PARENT );
		}
		$labels = array( 'IPAD' => 'Apple iPad', 'IPHONE' => 'Apple iPhone', 'APPLEOTHER' => 'Apple Mac & Watch' );
		$label  = isset( $labels[ $make ] ) ? $labels[ $make ] : $make;
		return array( self::LCD_PARENT, $label . ' ' . self::LCD_PARENT );
	}

	/* ---------------- "Others" categories split by brand ---------------- */

	/**
	 * MobileSentrix puts many models straight under "Others" (e.g. Board Components > Others > Pixel 6).
	 * Regroup them by brand, and Samsung by series:
	 *   Board Components > Google Board Components > Google Pixel 6 Board Components
	 *   Board Components > Samsung Board Components > Samsung A Series Board Components > Samsung Galaxy A12 (A125 / 2020) Board Components
	 */
	public static function regroup_others( array $labels, array $raw ) {
		$root = $labels[0];
		// Samsung series sitting straight under the top category (Board Components > Galaxy S Series > Galaxy S9)
		// go under the Samsung category; Edge models also get a Galaxy Edge category.
		if ( count( $raw ) >= 2 && preg_match( '/^galaxy\s+(s|note|a|j|tab|z)\s+series$/i', $raw[1], $gm ) && 'Board Components' === $root ) {
			$out = array( $root, 'Samsung ' . $root, 'Samsung ' . $raw[1] . ' ' . $root );
			if ( count( $raw ) >= 3 ) {
				$model = $raw[ count( $raw ) - 1 ];
				$full  = 0 === stripos( $model, 'samsung' ) ? $model : 'Samsung ' . $model;
				if ( preg_match( '/\bedge\b/i', $model ) ) {
					$out[] = 'Samsung Galaxy Edge Series ' . $root;
				}
				$out[] = str_replace( ',', '', $full ) . ' ' . $root;
			}
			return $out;
		}
		// Apple ranges straight under Board Components (iPhone, iPad, MacBook...) go under one Apple category.
		if ( count( $raw ) >= 2 && 'Board Components' === $root && preg_match( '/^(iphone|ipad|macbook|imac|ipod|apple watch|watch|airpods)$/i', $raw[1] ) ) {
			$range = preg_match( '/^macbook$/i', $raw[1] ) ? 'MacBook' : $raw[1];
			$out   = array( $root, 'Apple ' . $root, 'Apple ' . $range . ' ' . $root );
			if ( count( $raw ) >= 3 ) {
				$model = $raw[ count( $raw ) - 1 ];
				$out[] = str_replace( ',', '', 0 === stripos( $model, 'apple' ) ? $model : 'Apple ' . $model ) . ' ' . $root;
			}
			return $out;
		}
		if ( count( $raw ) < 3 || ! preg_match( '/^others?$/i', $raw[1] ) ) {
			return $labels;
		}
		$model = $raw[ count( $raw ) - 1 ];
		$l     = strtolower( $model );
		$brands = array(
			'/\b(galaxy|samsung)\b/'            => 'Samsung',
			'/\bpixel\b/'                       => 'Google',
			'/\b(moto|motorola|droid)\b/'       => 'Motorola',
			'/\btcl\b/'                         => 'TCL',
			'/\bsurface\b/'                     => 'Microsoft',
			'/\bcelero\b/'                      => 'Boost Mobile',
			'/\b(t-mobile|revvl)\b/'            => 'T-Mobile',
			'/\blg\b/'                          => 'LG',
			'/\b(iphone|ipad|macbook|apple)\b/' => 'Apple',
			'/\bhuawei\b/'                      => 'Huawei',
			'/\b(xiaomi|redmi|poco)\b/'         => 'Xiaomi',
			'/\boneplus\b/'                     => 'OnePlus',
			'/\bnokia\b/'                       => 'Nokia',
			'/\b(sony|xperia)\b/'               => 'Sony',
		);
		$brand = '';
		foreach ( $brands as $re => $b ) {
			if ( preg_match( $re, $l ) ) {
				$brand = $b;
				break;
			}
		}
		if ( '' === $brand ) {
			return $labels;
		}
		$suffix = ' ' . $root;
		$full   = 0 === stripos( $model, $brand ) ? $model : $brand . ' ' . $model;
		$out    = array( $root, $brand . $suffix );
		if ( 'Samsung' === $brand ) {
			$m = preg_replace( '/^(samsung\s+)?(galaxy\s+)?/i', '', $model );
			$series = '';
			if ( preg_match( '/^tab\b/i', $m ) ) {
				$series = 'Tab';
			} elseif ( preg_match( '/^note\b/i', $m ) ) {
				$series = 'Note';
			} elseif ( preg_match( '/^z\s*(fold|flip)/i', $m ) ) {
				$series = 'Z';
			} elseif ( preg_match( '/^([a-z])\d/i', $m, $mm ) ) {
				$series = strtoupper( $mm[1] );
			}
			if ( '' !== $series ) {
				$out[] = 'Samsung ' . $series . ' Series' . $suffix;
			}
			if ( preg_match( '/\bedge\b/i', $m ) ) {
				$out[] = 'Samsung Galaxy Edge Series' . $suffix;
			}
		}
		$out[] = str_replace( ',', '', $full ) . $suffix;
		return $out;
	}

	/* ---------------- model sub-collections ---------------- */

	/** The make for a product name: "Apple", "Samsung", "Google"... (from the LCD make list). */
	public static function brand_for( $name ) {
		$make = self::lcd_make( $name );
		if ( ! $make ) {
			return '';
		}
		return in_array( $make, array( 'IPHONE', 'IPAD', 'APPLEOTHER' ), true ) ? 'Apple' : $make;
	}

	/** The phone/tablet models a part is for: "Battery For iPad 3 / iPad 4 (Premium)" -> ["iPad 3", "iPad 4"] (at most 3). */
	public static function models_from_name( $name ) {
		$n = self::decode( strip_tags( (string) $name ) );
		if ( ! preg_match( '/\bfor\s+(.+)$/i', $n, $m ) ) {
			return array();
		}
		$out = array();
		$list = preg_replace( '/\([^)]*\)/u', ' ', $m[1] );
		foreach ( preg_split( '/\s+\/\s+|,|\s+&\s+|\s+and\s+/u', $list ) as $model ) {
			$model = str_replace( array( '(', ')' ), ' ', $model );
			$model = preg_replace( '/\([^)]*\)?/u', ' ', $model );
			$model = preg_replace( '/\b(refurbished|aftermarket|genuine|oem|premium|service pack|all colou?rs|with|without|frame)\b.*$/iu', '', $model );
			$model = trim( preg_replace( '/\s+/u', ' ', $model ), " -.,;" );
			if ( '' === $model || mb_strlen( $model ) > 40 || ! preg_match( '/\d|plus|pro|max|mini|air|note|edge|lite|ultra|fold|flip/i', $model )
				|| preg_match( '/\b(most|all|universal|various|multiple|phones?|tablets?|devices?)\b/i', $model ) ) {
				continue;
			}
			$out[] = $model;
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Model sub-collections: "Apple iPhone 6 Spare Parts" (under the brand's spare parts) and
	 * "Apple iPhone 6 LCD Assembly Screens & Digitisers" (under the make's LCD collection).
	 */
	public static function model_tags( $name, array $tags ) {
		$out   = array();
		$brand = self::brand_for( $name );
		if ( '' === $brand ) {
			return $out;
		}
		$parts = in_array( 'Spare Parts', $tags, true ) && ! in_array( 'Pre-Owned Devices', $tags, true );
		$lcd   = (bool) self::lcd_tags( $name );
		foreach ( self::models_from_name( $name ) as $model ) {
			$full = str_replace( ',', '', 0 === stripos( $model, $brand ) ? $model : $brand . ' ' . $model );
			if ( $parts ) {
				$out[] = $full . ' Spare Parts';
			}
			if ( $lcd ) {
				$out[] = $full . ' ' . self::LCD_PARENT;
			}
		}
		return $out;
	}

	/* ---------------- SEO (same as the Rank Math rules) ---------------- */

	public static function short_words( $name ) {
		$n     = self::decode( strip_tags( (string) $name ) );
		$n     = preg_replace( '/\([^)]*\)/u', ' ', $n );
		$n     = preg_replace( '/\b(refurbished|aftermarket|genuine|oem|service pack|all colou?rs)\b/iu', ' ', $n );
		$type  = $n;
		$model = '';
		$frame = '';
		if ( preg_match( '/^(.*?)\s+for\s+(.+)$/iu', $n, $m ) ) {
			$type  = $m[1];
			$model = preg_split( '/\s+\/\s+|,/u', $m[2] )[0];
		}
		if ( preg_match( '/\bwithout frame\b/i', $type ) ) {
			$frame = 'No Frame';
		} elseif ( preg_match( '/\bwith frame\b/i', $type ) ) {
			$frame = 'Frame';
		}
		$type  = preg_replace( '/\b(with|without) frame\b/iu', ' ', $type );
		$clean = function ( $t ) {
			$t = preg_replace( '/[^\p{L}\p{N}\s\-\.]/u', ' ', $t );
			return preg_split( '/\s+/u', trim( $t ), -1, PREG_SPLIT_NO_EMPTY );
		};
		$tw = array_slice( $clean( $type ), 0, 3 );
		if ( '' === trim( $model ) ) {
			$out = array();
			foreach ( $clean( $n ) as $word ) {
				if ( $out && strlen( self::slug( implode( ' ', array_merge( $out, array( $word ) ) ) ) ) > 65 ) {
					break;
				}
				$out[] = $word;
			}
			return $out;
		}
		$tail   = array_values( array_filter( array_merge( $tw, $frame ? array( $frame ) : array() ) ) );
		$budget = 65 - strlen( self::slug( implode( ' ', $tail ) ) ) - 1;
		$mw     = array();
		foreach ( $clean( $model ) as $word ) {
			if ( $mw && strlen( self::slug( implode( ' ', array_merge( $mw, array( $word ) ) ) ) ) > $budget ) {
				break;
			}
			$mw[] = $word;
		}
		return array_merge( $mw, $tail );
	}

	/** Web address for a product: the keyword as a slug, at most 90 characters (same as the import file). */
	public static function handle( $name ) {
		return rtrim( substr( self::slug( self::keyword( $name ) ), 0, 90 ), '-' );
	}

	public static function keyword( $name ) {
		$w = self::short_words( $name );
		return $w ? trim( implode( ' ', $w ) ) : trim( self::decode( $name ) );
	}

	public function seo_title( $kw ) {
		return self::trim_to( $kw, 42 ) . ' | Best UK Price';
	}

	public function seo_description( $kw, $blurb ) {
		$d = 'Buy ' . $kw . ' at ' . $this->cfg['store_name'] . '. ' . ( strlen( $blurb ) >= 40 ? $blurb : 'UK stock, fast delivery and great value.' );
		return self::trim_to( $d, 155 );
	}

	/** Strips our own SEO wrapper from a description, leaving the original text. */
	public static function original_description( $html ) {
		return trim( preg_replace( '#<!--c4p-seo-top-->.*?<!--/c4p-seo-top-->|<!--c4p-seo-bottom-->.*?<!--/c4p-seo-bottom-->#s', '', (string) $html ) );
	}

	/** Description: keyword first, the original text, then a sub-heading with the keyword and internal links. */
	public function seo_description_html( $kw, $original_html, $collection_title, $collection_handle ) {
		$k     = htmlspecialchars( $kw, ENT_QUOTES, 'UTF-8' );
		$store = htmlspecialchars( $this->cfg['store_name'], ENT_QUOTES, 'UTF-8' );
		$cat   = '';
		if ( $collection_handle ) {
			$cat = ' Browse more in <a href="/collections/' . rawurlencode( $collection_handle ) . '">' . htmlspecialchars( $collection_title, ENT_QUOTES, 'UTF-8' ) . '</a>';
		}
		$top = '<!--c4p-seo-top--><p><strong>' . $k . '</strong> is in stock at ' . $store . ' with fast UK delivery.</p><!--/c4p-seo-top-->';
		$bot = '<!--c4p-seo-bottom--><h2>Buy ' . $k . ' online</h2><p>' . $store . ' supplies phone and tablet repair parts and accessories across the UK, including ' . $k . '.' . $cat . ' or visit our <a href="/collections/all">shop</a>.</p><!--/c4p-seo-bottom-->';
		$orig = self::original_description( $original_html );
		return $top . ( '' !== $orig ? "\n" . $orig . "\n" : "\n" ) . $bot;
	}

	/** Our SEO titles end like this; anything else was written by a person and is left alone. */
	public static function is_our_seo_title( $t ) {
		$t = trim( (string) $t );
		return '' === $t || false !== strpos( $t, '| Best UK Price' ) || false !== strpos( $t, '| Cables 4 Phones' );
	}

	/* ---------------- Collection names, tree and menu ---------------- */

	const SUFFIXES = array( 'LCD Assembly Screens & Digitisers', 'Board Components', 'Spare Parts', 'Accessories', 'Game Console Parts', 'Game Console', 'Tools & Supplies' );

	/**
	 * Category tree worked out from the products: B is the parent of A when every product in A is also in B
	 * and B is the smallest such category. $sets: list of tag lists (one per product).
	 * Returns array( parents[lower] => lower parent, counts[lower] => products, names[lower] => tag ).
	 */
	public static function tag_tree( array $sets ) {
		$names = array();
		$count = array();
		$inter = array();
		foreach ( $sets as $tags ) {
			$low = array();
			foreach ( (array) $tags as $t ) {
				$t = trim( (string) $t );
				if ( '' === $t ) {
					continue;
				}
				$k           = strtolower( $t );
				$names[ $k ] = isset( $names[ $k ] ) ? $names[ $k ] : $t;
				$low[ $k ]   = true;
			}
			foreach ( $low as $k => $_ ) {
				$count[ $k ] = ( isset( $count[ $k ] ) ? $count[ $k ] : 0 ) + 1;
				$inter[ $k ] = isset( $inter[ $k ] ) ? array_intersect_key( $inter[ $k ], $low ) : $low;
			}
		}
		$parents = array();
		foreach ( $inter as $k => $sup ) {
			// 1) built from a parent name ("Apple Spare Parts iPad" is under "Apple Spare Parts")
			$words = '' === self::suffix_of( $names[ $k ] ) ? preg_split( '/\s+/', $k ) : array();
			for ( $i = count( $words ) - 1; $i > 0; $i-- ) {
				$cand = implode( ' ', array_slice( $words, 0, $i ) );
				if ( isset( $names[ $cand ] ) && isset( $sup[ $cand ] ) ) {
					$parents[ $k ] = $cand;
					continue 2;
				}
			}
			// 2) otherwise the smallest category holding all its products - for "... Spare Parts" style names only
			//    one of the same kind (a Spare Parts model sits under the brand's Spare Parts, never under an LCD one).
			$suf   = strtolower( self::suffix_of( $names[ $k ] ) );
			$brand = strtok( preg_replace( '/^others\s+/', '', $k ), ' ' );
			$best  = null;
			$score = null;
			foreach ( $sup as $a => $_ ) {
				if ( $a === $k || self::is_junk_tag( $a ) || ( $count[ $a ] === $count[ $k ] && strlen( $a ) >= strlen( $k ) ) ) {
					continue; // same products: the shorter name is the parent, never both ways
				}
				if ( '' !== $suf && strtolower( self::suffix_of( $names[ $a ] ) ) !== $suf ) {
					continue;
				}
				$same = ( strtok( preg_replace( '/^others\s+/', '', $a ), ' ' ) === $brand || $a === $suf ) ? 0 : 1;
				$sc   = array( $same, $count[ $a ], -strlen( $a ) );
				if ( null === $score || $sc < $score ) {
					$best  = $a;
					$score = $sc;
				}
			}
			if ( null !== $best ) {
				$parents[ $k ] = $best;
			}
		}
		// Categories shared by two sections (e.g. "Samsung" under Pre-Owned Devices and Board Components)
		// go under the one holding most of their products.
		$orphans = array();
		foreach ( $names as $k => $_ ) {
			if ( ! isset( $parents[ $k ] ) && '' === self::suffix_of( $names[ $k ] ) ) {
				$orphans[ $k ] = array();
			}
		}
		if ( $orphans ) {
			foreach ( $sets as $tags ) {
				$low = array_unique( array_map( 'strtolower', array_map( 'trim', (array) $tags ) ) );
				foreach ( $low as $k ) {
					if ( isset( $orphans[ $k ] ) ) {
						foreach ( $low as $a ) {
							if ( $a !== $k ) {
								$orphans[ $k ][ $a ] = ( isset( $orphans[ $k ][ $a ] ) ? $orphans[ $k ][ $a ] : 0 ) + 1;
							}
						}
					}
				}
			}
			foreach ( $orphans as $k => $co ) {
				$best = null;
				foreach ( $co as $a => $n ) {
					if ( ! self::is_junk_tag( $a ) && $count[ $a ] > $count[ $k ] && $n >= 0.6 * $count[ $k ] && ( null === $best || $n > $co[ $best ] || ( $n === $co[ $best ] && $count[ $a ] < $count[ $best ] ) ) ) {
						$best = $a;
					}
				}
				if ( null !== $best ) {
					$parents[ $k ] = $best;
				}
			}
		}
		return array( $parents, $count, $names );
	}

	private static function suffix_of( $t ) {
		foreach ( self::SUFFIXES as $s ) {
			if ( 0 === strcasecmp( substr( $t, -strlen( $s ) - 1 ), ' ' . $s ) || 0 === strcasecmp( $t, $s ) ) {
				return $s;
			}
		}
		return '';
	}

	/** "Apple iPad Mini" + "iPad Mini 2 (2013)" -> "Apple iPad Mini 2 (2013)" */
	private static function join_names( $base, $rest ) {
		if ( '' === trim( $base ) ) {
			return trim( $rest );
		}
		$b = preg_split( '/\s+/', trim( $base ) );
		$r = preg_split( '/\s+/', trim( $rest ) );
		if ( ! $r || '' === $r[0] ) {
			return trim( $base );
		}
		if ( 0 === strcasecmp( $b[0], $r[0] ) ) {
			return trim( $rest ); // rest already starts with the brand
		}
		// A series letter ("Galaxy S" of "Galaxy S Series") that the model repeats ("S21") is dropped.
		$last = end( $b );
		if ( count( $b ) > 1 && strlen( $last ) <= 2 ) {
			foreach ( $r as $w ) {
				if ( 0 === stripos( $w, $last ) ) {
					array_pop( $b );
					break;
				}
			}
		}
		for ( $k = count( $b ); $k > 0; $k-- ) {
			$tail = strtolower( implode( '', array_slice( $b, -$k ) ) );
			$used = '';
			for ( $j = 0; $j < count( $r ) && strlen( $used ) < strlen( $tail ); $j++ ) {
				$used .= strtolower( $r[ $j ] );
			}
			if ( $used === $tail && $j < count( $r ) + 1 && ( $k > 1 || $j > 1 || 0 === strcasecmp( end( $b ), $r[0] ) ) ) {
				return implode( ' ', array_merge( $b, array_slice( $r, $j ) ) );
			}
		}
		for ( $k = min( count( $b ), count( $r ) ); $k > 0; $k-- ) {
			if ( 0 === strcasecmp( implode( ' ', array_slice( $b, -$k ) ), implode( ' ', array_slice( $r, 0, $k ) ) ) ) {
				return implode( ' ', array_merge( $b, array_slice( $r, $k ) ) );
			}
		}
		return implode( ' ', array_merge( $b, $r ) );
	}


	/** Tags left by an old model split, e.g. "Samsung 2021) Spare Parts" - they empty out and are never shown in menus. */
	public static function is_junk_tag( $t ) {
		return substr_count( $t, ')' ) > substr_count( $t, '(' ) || substr_count( $t, '(' ) > substr_count( $t, ')' );
	}

	public static function tidy_name( $t ) {
		$t = trim( preg_replace( '/\s+/u', ' ', (string) $t ) );
		if ( preg_match( '/^Others (Spare Parts|Accessories|Board Components|LCD Assembly Screens & Digitisers)$/', $t, $m ) ) {
			return 'Other Brands ' . $m[1];
		}
		if ( preg_match( '/\bOthers\b/', $t ) && 'Others' !== $t ) {
			$t = trim( preg_replace( '/\s+/u', ' ', preg_replace( '/\bOthers\b/', ' ', $t ) ) );
		}
		// unmatched ")" left by an old model split, e.g. "Samsung 2021) A52 5G Spare Parts"
		if ( substr_count( $t, ')' ) > substr_count( $t, '(' ) ) {
			$t = trim( preg_replace( '/\s+/u', ' ', preg_replace( '/(^|\s)[^\s(]*\)(?=\s|$)/u', ' ', $t ) ) );
		}
		return $t;
	}

	/**
	 * Clean shop names for every category: "Apple Spare Parts iPad iPad Mini iPad Mini 2 (2013)" ->
	 * "Apple iPad Mini 2 (2013) Spare Parts". Tags (and so the collection rules and web addresses) stay the same.
	 */
	public static function display_names( array $names, array $parents, array $count = array() ) {
		$out  = array();
		$keys = array_keys( $names );
		usort( $keys, function ( $a, $b ) { return strlen( $a ) - strlen( $b ); } );
		$byk = array_flip( $keys );
		$get = function ( $k, $depth = 0 ) use ( &$get, &$out, $names, $parents, $byk ) {
			if ( isset( $out[ $k ] ) ) {
				return $out[ $k ];
			}
			$label = $names[ $k ];
			$res   = $label;
			if ( self::is_junk_tag( $label ) ) {
				$out[ $k ] = $label;
				return $label;
			}
			if ( $depth < 12 && '' === self::suffix_of( $label ) ) {
				// The name it was built from ("Apple Spare Parts iPad" + " iPad Mini"), else its place in the tree.
				$p     = '';
				$words = preg_split( '/\s+/', $label );
				for ( $i = count( $words ) - 1; $i > 0; $i-- ) {
					$cand = strtolower( implode( ' ', array_slice( $words, 0, $i ) ) );
					if ( isset( $names[ $cand ] ) && ! self::is_junk_tag( $cand ) ) {
						$p = $cand;
						break;
					}
				}
				$rest = '' !== $p ? trim( substr( $label, strlen( $names[ $p ] ) ) ) : $label;
				if ( '' === $p && isset( $parents[ $k ] ) ) {
					$p = $parents[ $k ];
				}
				if ( '' !== $p ) {
					$pd  = $get( $p, $depth + 1 );
					$suf = self::suffix_of( $pd );
					if ( '' !== $suf && 0 === strcasecmp( $rest, 'Others' ) ) {
						$out[ $k ] = 'Other ' . $pd;
						return $out[ $k ];
					}
					if ( '' !== $suf && strcasecmp( $pd, $suf ) ) {
						$base = trim( preg_replace( '/\s+Series$/i', '', substr( $pd, 0, -strlen( $suf ) - 1 ) ) );
						$base = trim( preg_replace( '/^Other Brands\b/', '', $base ) );
						$rest = trim( preg_replace( '/\s+' . preg_quote( $suf, '/' ) . '$/i', '', $rest ) );
						$res  = self::join_names( $base, $rest ) . ' ' . $suf;
					}
				}
			}
			$out[ $k ] = self::tidy_name( $res );
			return $out[ $k ];
		};
		foreach ( $keys as $k ) {
			$get( $k );
		}
		// Two categories must not end up with the same name: the one already called that keeps it,
		// the others keep their own (tidied) name.
		$seen = array();
		foreach ( $out as $k => $d ) {
			$seen[ strtolower( $d ) ][] = $k;
		}
		foreach ( $seen as $d => $ks ) {
			if ( count( $ks ) < 2 ) {
				continue;
			}
			// The bigger category keeps the name; the other becomes "... Compatible Spare Parts".
			$keep = $ks[0];
			foreach ( $ks as $k ) {
				$ck = isset( $count[ $k ] ) ? $count[ $k ] : 0;
				$cb = isset( $count[ $keep ] ) ? $count[ $keep ] : 0;
				if ( $ck > $cb ) {
					$keep = $k; // the category with most products keeps the name
				}
			}
			foreach ( $ks as $k ) {
				if ( $k === $keep ) {
					continue;
				}
				$suf = self::suffix_of( $out[ $k ] );
				$alt = '' !== $suf && strcasecmp( $out[ $k ], $suf ) ? trim( substr( $out[ $k ], 0, -strlen( $suf ) ) ) . ' Compatible ' . $suf : '';
				if ( '' === $alt || isset( $seen[ strtolower( $alt ) ] ) ) {
					$alt = self::tidy_name( $names[ $k ] );
					$alt = strtolower( $alt ) === $d ? $names[ $k ] : $alt;
				}
				$out[ $k ]                    = $alt;
				$seen[ strtolower( $alt ) ][] = $k;
			}
		}
		return $out;
	}

	/**
	 * Shop menu: main sections -> brands -> ranges (Shopify menus have 3 levels).
	 * Returns list of array( key, children => list ). $live[lower] = true when the collection has products and is shown.
	 */
	public static function menu_tree( array $parents, array $count, array $disp, array $live, $max_children = 30 ) {
		$order = array( 'spare parts', 'lcd assembly screens & digitisers', 'board components', 'accessories', 'pre-owned devices', 'game console', 'tools & supplies' );
		$kids  = array();
		foreach ( $parents as $k => $p ) {
			if ( ! empty( $live[ $k ] ) && ! self::is_junk_tag( $k ) ) {
				$kids[ $p ][] = $k;
			}
		}
		$pick = function ( $p, $level ) use ( $kids, $count, $disp, $max_children ) {
			$list = isset( $kids[ $p ] ) ? $kids[ $p ] : array();
			$suf  = self::suffix_of( $disp[ $p ] );
			if ( 2 === $level && '' !== $suf ) {
				// brands only: "Apple Spare Parts", not single models that happen to sit at this level
				$list = array_values( array_filter( $list, function ( $k ) use ( $disp, $suf ) {
					$base = trim( substr( $disp[ $k ], 0, -strlen( $suf ) ) );
					return ( '' !== $base && ! preg_match( '/\s/', $base ) ) || preg_match( '/^(Apple (iPhone|iPad|MacBook|Watch|iMac|Mac & Watch)|Samsung Galaxy|Google Pixel|Other Brands|T-Mobile)$/i', $base );
				} ) );
			} elseif ( 2 === $level ) {
				$list = array_values( array_filter( $list, function ( $k ) use ( $kids, $count ) {
					return ! empty( $kids[ $k ] ) || $count[ $k ] >= 10;
				} ) );
			}
			// Never the "... Compatible ..." duplicates of a range, nor part names ("Slider Key For OnePlus 9").
			$list = array_values( array_filter( $list, function ( $k ) use ( $disp ) { return false === stripos( $disp[ $k ], ' Compatible ' ) && ! preg_match( '/\sFor\s/i', $disp[ $k ] ); } ) );
			if ( 3 === $level ) {
				// Ranges first: the MobileSentrix sub-categories of the brand (iPhone, iPad, MacBook...),
				// not the single models that also sit under it.
				$ranges = array_values( array_filter( $list, function ( $k ) use ( $p ) { return 0 === strpos( $k, $p . ' ' ); } ) );
				if ( count( $ranges ) >= 2 ) {
					$list = $ranges;
				}
			}
			usort( $list, function ( $a, $b ) use ( $count ) { return $count[ $b ] - $count[ $a ]; } );
			$list = array_slice( $list, 0, $max_children );
			usort( $list, function ( $a, $b ) use ( $disp ) { return strnatcasecmp( $disp[ $a ], $disp[ $b ] ); } );
			return $list;
		};
		$roots = array();
		foreach ( $order as $r ) {
			if ( ! empty( $live[ $r ] ) ) {
				$roots[] = $r;
			}
		}
		$menu = array();
		foreach ( $roots as $r ) {
			$l2 = array();
			foreach ( $pick( $r, 2 ) as $b ) {
				$l2[] = array( 'key' => $b, 'children' => array_map( function ( $k ) { return array( 'key' => $k, 'children' => array() ); }, $pick( $b, 3 ) ) );
			}
			$menu[] = array( 'key' => $r, 'children' => $l2 );
		}
		return $menu;
	}

	/** Short menu label inside its section: "Apple iPhone Spare Parts" under "Apple Spare Parts" (in "Spare Parts") -> "iPhone". */
	public static function short_label( $title, $section = '', $parent = '' ) {
		$t = trim( $title );
		if ( '' !== $section && strcasecmp( $t, $section ) ) {
			$t = trim( preg_replace( '/\s*' . preg_quote( $section, '/' ) . '\s*$/i', '', $t ) );
		}
		if ( '' !== $parent ) {
			$brand = trim( preg_replace( '/\s*' . preg_quote( $section, '/' ) . '\s*$/i', '', $parent ) );
			$brand = trim( preg_replace( '/^Other Brands$/i', '', $brand ) );
			if ( '' !== $brand && 0 === stripos( $t . ' ', $brand . ' ' ) && strlen( $t ) > strlen( $brand ) ) {
				$rest = trim( substr( $t, strlen( $brand ) ) );
				if ( preg_match( '/^[\d"(]/', $rest ) ) {
					// "13" on its own says nothing: keep the range, drop only the maker ("iPhone 13").
					$maker = strtok( $brand, ' ' );
					$rest  = 0 === stripos( $t, $maker . ' ' ) ? trim( substr( $t, strlen( $maker ) ) ) : $t;
					if ( preg_match( '/^[\d"(]/', $rest ) ) {
						// The maker is the whole brand ("OnePlus 2"): keep it.
						$rest = $t;
					}
				} elseif ( preg_match( '/^One$/i', $rest ) ) {
					$rest = $t;
				}
				$t = $rest;
			}
		}
		$t = trim( preg_replace( '/\s+Compatible$/i', '', $t ) );
		return '' === $t ? $title : $t;
	}
}
