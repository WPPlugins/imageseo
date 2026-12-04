=== Image SEO - AI-Driven Image SEO Optimizer  ===
Contributors: wpchill, silkalns
Tags: seo, ai optimization, optimize images, ranking, social media
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.2.20
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Improve your images alt, title, captions and filenames for better SEO rankings. Free account: 10 images a month. Paid plans for more.

== Description ==

**The free account includes 10 images a month**, so you can check the results on your own images before paying. Larger libraries need a paid plan.

Optimize images alternative texts, titles and captions with SEO friendly content. This process can be done directly on upload or by bulk optimizing your media library. Save time while also improving your accessibility and SEO ranking.

Beside alt tags, titles and captions, ImageSEO also generates Social Media preview cards for your posts, pages and galleries using the Open Graph protocol (og tag).

You can also manually edit or optimize the alt tags and filenames directy from your Media Library.

= Optimize images through AI =

ImageSEO helps grow organic and social traffic. Auto optimize your images alt, captions, filenames and titles for SEO using Artificial Intelligence.
The plugin is ideal for photographers, journalists, newspapers, agencies, bloggers.

= WHY USE IMAGE SEO WORDPRESS PLUGIN ? =

To grow your organic traffic : more than 20% of Google searches comes from Google Images.
To increase your position in the SERP you need to optimize your ALT texts and rename your files.

= GETTING STARTED WITH IMAGE SEO ? =

Step 1 : download and activate ImageSEO.
Step 2 : create an account on ImageSEO from the plugin dashboard to get an API Key.
Step 3 : Enter and save your API Key.
Step 4 : Bulk optimize your images, and improve your images SEO ranking.

ImageSEO learning centre: [https://imageseo.io/documentation/getting-started-wordpress/](https://imageseo.io/documentation/getting-started-wordpress/?utm_source=wordpress.org&utm_medium=web&utm_campaign=description)
ImageSEO best practices : [https://imageseo.io/blog](https://imageseo.io/blog/?utm_source=wordpress.org&utm_medium=web&utm_campaign=description)

= How does ImageSEO work ? =

We use Artificial Intelligences (AI) to analyze your images and fill out your alt tags, titles, captions and file names with the best results.

= FEATURES =

- Auto write images alt tags, captions, titles and filenames when you upload images in the Library.
- Generate social media cards for Twitter, Facebook, LinkedIn and Pinterest.
- Image bulk optimization: automatically rewrites with SEO friendly content your missing alt tags, titles, captions and image names.
- See how many alternative texts (alt) are missing
- Compatibility with WooCommerce, Featured images and WordPress Gallery Plugins: NextGEN, Photo Gallery, Responsive Photo Gallery, FooGallery.

= What about the Premium? =

Image SEO is free for small websites (10 images/month). Premium plans start at 4,99€ and increases your images optimization limit to 100. We offer professional support to premium users and payment are secured by Stripe. More info here : [https://imageseo.io/pricing/](https://imageseo.io/pricing/?utm_source=wordpress.org&utm_medium=web&utm_campaign=description)

= Optimize Image for SEO Ressources =

Read the [ultimate guide about image SEO optimization](https://imageseo.io/images-seo-optimization/) to learn more about alternative texts (alt, alt tag or alt text), EXIF Data, Figure and Figcaption, Title text and Title tag, Legend, srcset attribute, responsive images, Lazy load, image sitemaps, etc.

== Installation ==

= Minimum Requirements for ImageSeo =
* WordPress 4.5 or greater
* PHP version 7.4 or greater

1. Go to Plugins > Add New.
1. Search for "imageseo".
1. Click "Install Now".

OR

1. Download the zip file.
1. Upload the zip file via Plugins > Add New > Upload.

== Frequently Asked Questions ==

= What is an alternative text (alt) ? =
An alt tag, also known as "alt attribute" and "alt description," is an HTML attribute applied to image tags to provide a text alternative for search engines. Images with alt texts positively impact SEO. (ie : <img alt="This is the logo of ImageSEO, the best image SEO plugin for WordPress">).

= Do I lose my optimizations if I downgrade my plan ? =

Of course not !

= What is the difference between alt text and alt tag ? =

Alt text (alternative text), also known as "alt attribute," “alt description", or technically incorrectly as "alt tag”, is used within a HTML code to describe the appearance and function of an image on a page. There is no difference between alt text and alt tag.

= How to write alt text ? =

Alt text should be short but descriptive. You need to describe your image in 2-3 words.

= Does ImageSEO integrates with other plugins? =

We are compatible with multiple plugins, including Modula, Featured Images, WooCommerce, NextGen Photo Gallery, Responsive Photo Gallery, FooGallery, Custom Post Type Images. ImageSEO also works with every image version : – full-sized optimized image, – full-sized WebP image, – optimized thumbnails, – WebP thumbnails, and many others.

= Is Image SEO available in my language? =

Image SEO works in every language.

= Where do I report security bugs found in this plugin? =

Please report security bugs found in the source code of the Optimize images ALT Text (alt tag) & names for SEO using AI plugin through the [Patchstack Vulnerability Disclosure  Program](https://patchstack.com/database/vdp/9e5fb9d2-3cce-4965-ba48-ba154d54c811). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin."

== Screenshots ==

1. Bulk Optimization Process
2. Bulk Optimization Tab
3. Social Cards for posts
4. Media library images before optimization
5. Media library images after optimization
6. ImageSEO settings tab
7. Social Cards configuration tab

== Changelog ==

= 3.2.20 =
* Fixed: after renaming an image, Elementor pages could still point to the old file name (for example in backgrounds, and in widgets that store only the image address). ImageSEO now also updates the addresses Elementor stores, and has Elementor rebuild the cached files of the pages concerned.
* Fixed: renaming an image could also change a different file's address that starts with the same name, such as photo.jpg.webp.
* Fixed: images with accented or other non-English letters in the file name are now updated in Elementor too.
* New: the repair list has a "Restore" link for each repaired item, which puts back the value it had before the repair. It only works while the item is unchanged since the repair.

= 3.2.19 =
* Compatibility: tested with WordPress 7.2.
* Fixed: renaming an image could make data that other plugins store (for example page builders and galleries) unreadable, when that data held the image's address. Since 3.1.0 the address was replaced as plain text; it is now replaced safely.
* Repair: after updating, ImageSEO checks once in the background for data that earlier versions made unreadable this way, and repairs it only where it can prove the cause. A backup of each repaired value is kept, and site admins see a notice with the list of what was found.
* Fixed: with WordPress's new in-browser image processing (Chrome and Edge), renaming on upload could be silently undone. ImageSEO now waits until the upload has finished.
* Fixed: saving a post that was open while an image was renamed could publish a broken image. The old image address is now updated when you save.
* Fixed: thumbnails of photos larger than 2,560 pixels kept the old file name after a rename.
* Fixed: a PHP warning after generating alt text for a single image.

= 3.2.18 - 14.11.2026 =
* Fixed: an error that could stop posts from publishing and break the first page view on some sites.

= 3.2.17 - 10.11.2026 =
* Improvement: before you connect an account, the Welcome screen shows how many of your images have no alt text, what the free plan includes, and a link to try one image with no signup.
* Improvement: "Buy more credits" now appears only once an account is connected.
* New: a one-time, dismissible review invitation after a bulk run that optimizes 25 or more images with no failures. It never shows again once dismissed.

= 3.2.16 - 25.08.2026 =
* Fix: image generation silently skipped every image on sites where a CDN or performance plugin appends a cache-busting query string (e.g. photo.webp?ver=123) to attachment URLs — the file extension is now derived from the URL path only. This affected automatic alt text on upload AND the manual Optimize button.
* The on-upload extension rejection now logs a line to the PHP error log instead of failing silently.

= 3.2.15 - 18.08.2026 =
* Fix: the "Visit website" link in the settings screen pointed at a domain that no longer exists; it now opens imageseo.io.

= 3.2.14 - 14.08.2026 =
* Improvement: the "update available" notice now appears on every admin screen, not only the ImageSEO pages, so a pending update is not missed.
* Fix: the plugin reported its own version as 3.2.12 while running 3.2.13, which made version checks and support diagnostics show the wrong version.

= 3.2.13 - 14.08.2026 =
* Fix: a bulk optimization that could no longer resume no longer reports itself as a stuck run forever. A run left marked "running" by an interrupted or very old optimization now clears itself, instead of repeatedly reporting a stall that no longer exists. Genuinely stalled runs are still detected and reported as before.

= 3.2.12 - 14.08.2026 =
* Fix: an uploaded image could be sent for optimization twice, consuming two credits for one upload. This happened for large images (whose thumbnails are generated in a second pass) and will be the default for every upload under WordPress 7.1's client-side media processing. Uploads are now processed once.
* Compatibility: tested with WordPress 7.1, including its client-side media processing and iframed post editor.
* Fix: the post edit screen no longer emits a PHP warning on sites that never configured social media post types.

= 3.2.11 - 13.07.2026 =
* Reliability: a stalled bulk optimization is now detected and reported on any wp-admin page load (previously only when you reopened the ImageSEO screen), so a stuck run on a locked-down or dead-cron host surfaces instead of failing silently.
* New: a Health tab with at-a-glance install diagnostics (API connection, plugin version, recent activity).
* New: an in-plugin banner prompts you to update when a newer version is available, and update hints are added to error messages.
* Fix: a few default settings could be missed on a brand-new install until the first save, due to a key-conversion bug in three more places (same class as the 3.2.10 fix).
= 3.2.10 - 10.07.2026 =
* Fix: the API key was stored under two different option names read by different features, so long-lived installs could end up with working credits/validation but failing generation (or vice versa). All features now fall back to the other stored key, and a request that succeeds with the alternate key re-saves it under both names (self-healing).
* Fix: saving any setting could silently corrupt other stored options (including the API key) due to a key-conversion bug in the settings save path. Saves no longer drop the original option names.
* Improvement: alt-text generation errors in the editor and media library now explain what actually went wrong (e.g. an unsupported file type such as SVG/GIF, the exact API error, or "your server could not reach the ImageSEO API") instead of the unhelpful "ImageSEO Error: error".
* Fix: the filename-optimization error path returned a boolean instead of the failure details.

= 3.2.9 - 05.07.2026 =
* Fix: an empty batch (all images filtered/unsupported) now advances instead of leaving the run stuck at 'running'.
* Fix: batch re-checks are capped (~10 min) so a batch that never resolves can't loop forever.
* Fix: a run stuck with no progress for >15 min is treated as stale and can be restarted (dead WP-Cron recovery).
* New: the plugin now pings the API when it detects a stuck run, so support can spot dead-cron stalls.

= 3.2.8 - 05.07.2026 =
* Fix: bulk optimizer no longer wedges at "Batch ID not found" when the API returns a 2xx response without a usable batch ID. The run now stops cleanly with a clear error and can be restarted.

= 3.2.7 - 12.06.2026 =
Fixed: Bulk optimization no longer stalls when the API returns an error; the real error is surfaced and the run stops cleanly instead of failing with a "Batch ID not found" message
Fixed: Images with uppercase file extensions (e.g. .JPG, .PNG) are now optimized correctly instead of being skipped, which previously could leave a bulk run stuck
Fixed: Clicking "Optimize" (or "Try again") while a bulk run is already in progress no longer restarts it from the beginning and re-charges credits for already-optimized images

= 3.2.6 - 05.06.2026 =
Fixed: Bulk optimization no longer shows a false "limit reached" message when the API is temporarily unreachable; the real error is surfaced instead

= 3.2.5 - 20.05.2026 =
Changed: Marked compatibility with WordPress 7.0

= 3.2.2 - 09.12.2025 =
Fixed: Issue preventing settings to be displayed

= 3.2.1 - 18.03.2025 =
Fixed: Issue with optimization on image upload and gutenberg editor

= 3.2.0 - 31.01.2025 =
Added: Gutenberg functionality

= 3.1.4 - 29.11.2024 =
Fixed: Bug with alt text

= 3.1.3 - 22.11.2024 =
Added: Support for WebP images

= 3.1.2 - 19.07.2024 =
Added: Optimize image title
Added: Optimize image caption
Changed: UI Changes and wording
Fixed: Vulnerability issue

= 3.1.1 - 8.07.2024 =
Added: Filter to know when api key is validated

= 3.1.0 - 14.03.2024 =
Changed: Refactored code to integrate new API
Changed: Updated UI for better user experience ( still needs improvements )

= 3.0.2 - 28.02.2024 =
Fixed: File Path update

= 3.0.1 - 14.02.2024 =
Changed: Code cleaning

You can read the complete changelog [here](https://github.com/WPChill/imageseo-wordpress/blob/master/changelog.txt)

== Upgrade Notice ==

= 3.1.2 =
- You can now optimize image title and caption and fixed a vulnerability issue.
