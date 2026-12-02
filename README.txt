C4P MobileSentrix -> Shopify Sync  (v1.0)
==========================================

Shopify version of the WordPress plugin "C4P MobileSentrix Sync" (v1.17.0), with the same rules.
It runs on its own on your web hosting (no WordPress needed) and works on your Shopify store
through the Shopify Admin API.

WHAT IT DOES EVERY DAY
- Mon-Sat (light run): updates stock and prices of every MobileSentrix product in Shopify.
- Sunday (full run): also adds new MobileSentrix products (parts, accessories and pre-owned
  devices), adds missing photos and reloads the MobileSentrix category list.
- Products MobileSentrix no longer lists are set to 0 stock.
- Then it tidies every product changed since the last run - from MobileSentrix or added any
  other way - and makes any draft that is in stock, priced and categorised live.

RULES COPIED FROM THE WORDPRESS PLUGIN
- Selling price = MobileSentrix price + 55% (setting markup_percent).
- Your MobileSentrix price is saved as the Shopify "Cost per item", so Shopify shows your profit.
- Seller = MobileSentrix (saved on each product as custom.seller).
- Condition = New, unless MobileSentrix gives a grade (Used - A) or the name says used,
  pre-owned, refurbished or Grade A-D. Warranty, brand, model, grade, colour, storage etc.
  are saved as product details (metafields custom.*).
- Categories: the MobileSentrix category tree becomes Shopify tags and automatic collections
  with the website's names (Spare Parts > Samsung Spare Parts > ...; Accessories; Game Console).
  Products without a MobileSentrix category are sorted by name (cases, screen protectors,
  USB cables, charger plugs, tools...). Pre-owned devices go under Pre-Owned Devices >
  brand > model (e.g. "Samsung Galaxy S9").
- LCD screens and their adhesive seals also go in "LCD Assembly Screens & Digitisers" and
  "<Make> LCD Assembly Screens & Digitisers" (new makes get a new collection).
- SEO: focus keyword from the name; SEO title "<keyword> | Best UK Price"; meta description;
  keyword first in the description, a "Buy <keyword> online" sub-heading and links to the
  collection and shop; short, clean web address (old addresses redirect).
- Image alt text = product name. MobileSentrix full-size photos are used.
- Description only in the description (Shopify has no separate short description).
- New products start as drafts and go live once in stock. Out-of-stock items stay drafts
  and are checked again every day.
- Anything you wrote yourself (your own SEO title, for example) is not overwritten.

INSTALL
1. Upload the folder c4p-shopify-sync to your web hosting (for example next to public_html,
   or inside it - the .htaccess files keep config and data private).
2. Copy config.sample.php to config.php and fill in:
   - shopify_client_id and shopify_client_secret (from the "C4P MobileSentrix Sync" app in
     the Shopify Dev Dashboard > Settings), or a shpat_ access token.
   - ms_consumer_name, ms_consumer_key, ms_consumer_secret (the same MobileSentrix API
     details you used in the WordPress plugin).
   - cron_key: any long random password.
3. Connect to MobileSentrix once: open
   https://YOUR-SITE/c4p-shopify-sync/authorize.php?key=YOUR_CRON_KEY
   sign in, and you are sent back ("Connected"). MobileSentrix must allow this return address
   (ms_callback_url); if they only allow the old one, ask them to add it, or paste an access
   token + secret into config.php instead.
4. Check: php sync.php test   (both should say OK)
5. Add a cron job every 10 minutes:
   */10 * * * *  php /full/path/c4p-shopify-sync/sync.php >/dev/null 2>&1
   (or, if your hosting only does web cron:
   https://YOUR-SITE/c4p-shopify-sync/sync.php?key=YOUR_CRON_KEY )
6. First import: php sync.php full   (or wait for the next run after 3am; the first run
   imports everything over several cron runs - progress: php sync.php status, log: data/log.txt)

SHOPIFY APP PERMISSIONS NEEDED
write_products, read_products, write_inventory, read_inventory, read_locations,
write_publications, read_publications, write_files, read_files

FILES
sync.php        the job (cron)
authorize.php   one-time MobileSentrix sign-in
config.php      your settings (private)
lib/            code: rules.php (the rules), clients.php (APIs), engine.php (the job)
data/           state, links between MobileSentrix and Shopify products, log (private)
