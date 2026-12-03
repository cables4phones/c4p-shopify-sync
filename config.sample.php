<?php
/**
 * C4P MobileSentrix -> Shopify Sync : settings.
 *
 * Copy this file to config.php and fill in the four "YOU FILL IN" blocks.
 * Keep config.php private (the included .htaccess blocks it from the web).
 */
return array(

	/* ---------------- Shopify (YOU FILL IN) ---------------- */
	// Your store's myshopify address.
	'shopify_shop'          => '8hnees-ty.myshopify.com',
	// EITHER the app's Client ID + Client secret (Shopify Dev Dashboard app, recommended)...
	'shopify_client_id'     => '',
	'shopify_client_secret' => '',
	// ...OR an Admin API access token that starts with shpat_ (older "custom app" in the admin).
	'shopify_access_token'  => '',
	'shopify_api_version'   => '2026-10',

	/* ---------------- MobileSentrix (YOU FILL IN) ---------------- */
	'ms_base_url'           => 'https://www.mobilesentrix.co.uk',
	'ms_consumer_name'      => '',
	'ms_consumer_key'       => '',
	'ms_consumer_secret'    => '',
	// Leave these two empty and open authorize.php once to connect, OR paste the access token
	// you already have (WordPress > WooCommerce > MobileSentrix Sync uses the same kind of token).
	'ms_access_token'        => '',
	'ms_access_token_secret' => '',
	// Where MobileSentrix sends you back after you sign in (the address of authorize.php on your hosting).
	'ms_callback_url'        => 'https://www.cables4phones.com/c4p-shopify-sync/authorize.php',

	/* ---------------- Web-cron password (YOU FILL IN) ---------------- */
	// Only needed if your hosting can only call a web address on a timer (no "php" cron).
	// Then use: https://your-site/c4p-shopify-sync/sync.php?key=THIS_VALUE
	'cron_key'              => '',

	/* ---------------- Rules (same as the WordPress plugin) ---------------- */
	'markup_percent'  => 55,            // selling price = MobileSentrix price + 55%
	'price_ending'    => 'none',        // none | 99
	'stock_buffer'    => 0,             // hold back this many from the MobileSentrix quantity
	'seller_name'     => 'MobileSentrix',
	'store_name'      => 'Cables 4 Phones',
	'new_status'      => 'draft',       // new products start as drafts; they go live once in stock
	'import_images'   => true,
	'include_devices' => true,          // also pre-owned devices
	'discover_new'    => true,          // add new MobileSentrix products (Sundays, with the full run)
	'weekly_full'     => true,          // Mon-Sat: stock + price only; Sunday: also new products + photos
	'daily_hour'      => 3,             // start the daily run after this hour (UK time)
	'timezone'        => 'Europe/London',
	'weight_unit'     => 'KILOGRAMS',   // the unit MobileSentrix weights are in: KILOGRAMS | GRAMS | POUNDS | OUNCES
	'tidy_all'        => true,
	// Website category descriptions (compatible models) are copied onto the matching collections.
	'wp_categories_url' => 'https://cables4phones.com/wp-json/wc/store/v1/products/categories',          // also tidy products added to Shopify any other way (categories, SEO, alt text)

	// MobileSentrix top-level category id => the collection it belongs under (same as the plugin's root map).
	'root_map'        => array(
		165  => 'Spare Parts',
		630  => 'Game Console',
		7490 => 'Accessories',
	),

	/* ---------------- Running ---------------- */
	'max_seconds'     => 240,           // work for up to this long per cron run, then carry on next run
	'page_size'       => 50,
);
