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
		foreach ( preg_split( '/\s+\/\s+|,|\s+&\s+|\s+and\s+/u', $m[1] ) as $model ) {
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
}
