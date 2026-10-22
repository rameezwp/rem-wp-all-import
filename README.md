# XML, CSV Importer & Kyero Feed for Real Estate Manager
<p>Easily Import property listings in <a href="https://webcodingplace.com/real-estate-manager-wordpress-plugin/">Real Estate Manager</a> plugin using this addon and WP All Import plugin. CSV and XML files are supported. Properties can also be exported as a <a href="https://www.kyero.com/">Kyero</a> v3 XML feed.
</p>

<h2 id="item-description__quick-links">Quick Links</h2>
<ul>
	<li><a href="http://kb.webcodingplace.com/real-estate-manager/importer-for-wp-all-import-xml-csv/">Documentation</a></li>
</ul>

## Importing (WP All Import)

1. Create a new import in WP All Import and choose **Properties** as the post type.
2. Open **Real Estate Manager Settings** and drag your data into the fields. Every field from the REM fields builder is listed automatically.
   * Select fields (type, purpose, status...) accept the option value or label in any case.
   * Country accepts a name or ISO code (`Spain`, `ES`); State accepts a name or code (`Málaga`, `MA`).
   * Features: one per line, or separated by `|` or commas.
3. Map images in **Property Gallery Images** and files in **Property Attachments**.

### Importing a Kyero feed

Set **Source Format** to **Kyero v3**, then map only:

* Title, e.g. `{type[1]} in {town[1]}`
* Content, e.g. `{desc[1]/en[1]}` (left empty, the description in the Kyero language from the settings is used)
* Unique identifier: `{id[1]}`

Price, purpose, type, location, beds, baths, area (converted from m² to the REM area unit), features and images are mapped automatically. Any REM field you map yourself overrides the feed value. Images are downloaded once and reused on later runs; turn this off under **Properties > Kyero Feed** to use the WP All Import image section instead.

## Exporting a Kyero feed

Go to **Properties > Kyero Feed**.

* **Feed URL**: give this to Kyero. It contains a secret key; *Generate new URL* revokes the old one.
* **Download XML**: save the feed as a file.
* The feed is cached in `wp-content/uploads/rem-kyero/` and rebuilt a minute after properties change, once a day, or with *Rebuild now*.
* Listings missing data Kyero requires (price, type, town, province, images) are listed after each build.

Settings:

* **Languages**: with WPML or Polylang every published translation is exported in `<desc>` and `<url>` under its language code; otherwise the chosen language is used.
* **Contact details**: the property agent's email, mobile and WhatsApp, with site-wide fallbacks.
* **Property types / Purposes**: map REM values to Kyero types and to `sale`, `month` or `week`. The same mapping is used in reverse when importing.
* **Extra fields**: choose the REM field holding ref, plot, new build, energy ratings, cadastral reference, virtual tour, notes, prime, etc.
* Exclude by status, or per property from the *Kyero Feed* box on the edit screen.

Developer hooks: `rem_kyero_property_data` (change or skip a property), `rem_kyero_query_args`, `rem_kyero_languages`, `rem_kyero_area_factor`, `rem_kyero_import_values`, `rem_kyero_imported_property`, `rem_wpai_property_fields`.

<h2 id="item-description__changelog">Changelog</h2>

= 2.0.2 - 22 October 2026 =

* Bug Fixed: Kyero feed validation - <video_url> only contains YouTube/Vimeo links; other video links are exported as <virtual_tour_url> when no tour is set
* Bug Fixed: Kyero feed validation - <location> is only written when both latitude and longitude are valid ("lat, lng" in the latitude field is also accepted)

= 2.0.1 - 22 October 2026 =

* Bug Fixed: Kyero feed failed validation for WebP (and other non JPG/PNG/GIF) images. They are now exported as a cached JPEG copy (max 2048px, filter `rem_kyero_converted_image_max_size`)

= 2.0 - 21 October 2026 =

* Feature Added: Kyero v3 XML feed export with secret feed URL, download, caching and automatic rebuilds
* Feature Added: WPML / Polylang translations in the Kyero feed
* Feature Added: Kyero v3 import mode with automatic field mapping
* Improved: fields are read from Real Estate Manager, so custom fields from the fields builder can be imported
* Improved: select, country and state values are matched by name or code
* Improved: features can be separated by new lines, | or commas
* Improved: prices accept currency symbols and ranges; REM price meta is kept in sync
* Bug Fixed: re-imports no longer keep removed gallery images or duplicate attachments
* Bug Fixed: file attachments were cleared on every import
* Bug Fixed: the add-on only shows for the Properties post type and warns when Real Estate Manager is missing

= 1.6 - 29 February 2020 =

* Feature Added: First gallery image is set to Featured Image

= 1.5 - 4th February 2020 =

* Feature Added: Import property attachments

= 1.4 =

* Feature Added: now Property Features can also be set when importing. 

= 1.3 =

* Bug Fixed: only 2 property images are saving is fixed.

= 1.2 =

* Support added for free version also

= 1.1 =

* Bug Fixed: activation error

= 1.0 =

* Initial Release