=== Search Regex ===
Contributors: johnny5
Donate link: http://searchregex.com/donation/
Tags: search, replace, regex, regular expression, database
Tested up to: 7.2
Stable tag: 3.6.0
License: GPLv3

Search Regex adds a powerful set of search and replace functions to WordPress posts, pages, custom post types, and other data.

== Description ==

Search Regex adds a powerful set of search and replace functions to WordPress posts, pages, custom post types, and other data sources. These go beyond the standard searching capabilities, and allow you to search and replace almost any data stored on your site. In addition to simple searches you have the full power of PHP's regular expressions at your disposal.

You can use this to do things like:
- Help migrate a site from one domain to another
- Update URLs in links and images
- Perform site-wide changes

Search filters can be created to match any column of any WordPress table. For example:
- Find all posts in a category
- Find all post meta data without a post
- Find all posts in a date range

Search Regex handles small and large sites.

Search Regex has been tested with PHP from 7.4 to 8.6.

== What can I search? ==

You can search:
- Posts
- Pages
- Any custom post type
- Comments (including spam)
- Users
- Meta data
- WordPress options

Full regular expression support is provided, and you can capture data and use it in the replacement.

== Actions ==

A variety of actions can be performed on matching results:
- Modify and replace the result
- Delete the result
- Export to CSV and SQL
- Perform custom PHP action

== Modify and Replace Data ==

Results can be individually modified by clicking on the item to change, and using the popup modifier.

Bulk modifications can be performed against all matching results.

The types of modification depend on the data being changed:
- Numbers can be added or subtracted to existing numbers
- Hours, days, weeks, and months, can be added to dates
- Tags and categories can be added, removed, and substitued

Custom shortcodes are supported that allow dynamic data to be included:
- Add the current date and time, in any format, to content
- Insert data from other columns. For example, insert the category into the title
- Transform existing data. For example, convert case, change underscores to dashes.

== AI agents ==

On WordPress 6.9 and later, Search Regex provides abilities that AI agents can use, for example through the MCP Adapter plugin. Agents can list the sources, search, and preview a replacement. They have the same access as the user they are connected as.

Agents can't change anything unless an administrator enables 'Allow AI agents to replace data' in the options. When enabled, an agent must say how many rows it expects to change, and nothing is replaced if more rows match.

== Example uses ==

Some ideas for potential uses:
- Delete all comments that match a phrase
- Add a category to all matching posts
- Remove orphaned meta data

== Support ==

Please submit bugs, patches, and feature requests to:

[https://github.com/johngodley/search-regex](https://github.com/johngodley/search-regex)

Please submit translations to:

[https://translate.wordpress.org/projects/wp-plugins/search-regex](https://translate.wordpress.org/projects/wp-plugins/search-regex)

== Installation ==

The plugin is simple to install:

1. Download `search-regex.zip`
1. Unzip
1. Upload `search-regex` directory to your `/wp-content/plugins` directory
1. Go to the plugin management page and enable the plugin
1. Configure the options from the `Tools/Search Regex` page

You can find full details of installing a plugin on the [plugin installation page](https://searchregex.com/support/installation/).

== Translations ==

Translations are provided by WordPress itself. You can update the translations by going to the Dashboard > Updates section of WP admin.

== Screenshots ==

1. Search options
2. Inline search and replace
3. Inline editor

== Documentation ==

Full documentation can be found on the [Search Regex](http://searchregex.com/) site.

== Upgrade Notice ==

= 2.0 =
* Entirely new rewrite of the plugin. Requires minimum PHP 5.6 and is compatible with all versions (tested up to 8.0).

= 3.0 =
* Major update adding advanced search filters, modifications to any column, and a variety of actions (including exporting to SQL).

= 3.1.0 =
* Set PHP 7.0 and WP 6.4 as the baseline. Plugin now uses WP supplied translations

= 3.2 =
* Set PHP 7.2 as the minimum

= 3.3 =
* Set PHP 7.4 as the minimum

= 3.5 =
* Changes to optional capabilities system

= 3.6 =
* Requires WordPress 6.7. Users can no longer be deleted, options are limited to network administrators on multisite, and SQL exports leave out joined columns such as categories and meta

== Changelog ==

= 3.6.0 - December 2026 =
* Add abilities so AI agents can search and preview replacements (WordPress 6.9+)
* Add an option to let AI agents replace data, which is off by default
* Users can no longer be deleted, as this also deletes everything they have written
* Various improvements to capabilities
* Fix excluding a category or tag missing posts without that taxonomy, and returning posts that have it
* Fix searching by both category and tag finding nothing
* Fix a regular expression condition missing rows when it has an alternative condition
* Fix category and tag searches counting a post more than once, or comparing the wrong ID
* Fix an error when filtering by whether a post has a parent, or comment meta has a comment
* Fix bulk delete removing rows that only matched because of an earlier delete, such as child pages
* Fix bulk actions changing too many or too few rows
* Fix bulk actions stopping at the first row that cannot be saved. Rows that cannot be saved or deleted are now listed
* Fix 'Modify Matches' removing all categories or tags when none are chosen
* 'Replace All' is now disabled until a category or tag change has a value chosen
* Fix being unable to save a row after removing one of its categories or tags
* A meta filter for any key and any value is now an error, instead of being ignored
* Fix replacing a category or tag with one that does not exist removing it
* Fix a date being changed by the wrong amount after switching from 'Set Value'
* Fix switching tabs during a bulk action repeating some of the changes
* Fix only the first change being made when changing meta data, categories, or tags twice
* Fix 'Run Action' skipping rows when the hook changes what matches
* Fix a cancelled search replacing the progress of a later action
* Fix the form staying locked, or showing 'Cancel', after a bulk action has ended
* Fix WP-CLI '--limit' counting rows that cannot be replaced
* Fix dates being saved and searched in UTC instead of as they were picked
* Fix a meta value in the row editor no longer overwrites other values with the same key
* Fix error when saving settings before dismissing the version notice
* Fix progress not showing when an action finishes in one request
* Fix rows being skipped and repeated when searching three or more sources

= 3.5.1 - October 6th 2026 =
* Fix security issue with serialized user meta (found by R3D)
* Don't allow serialized data to be saved (partial serialized support is removed)
* Improve shortcode handling
* Fix bug replacing shortcodes in some situations

= 3.5 - October 5th 2026 =
* Simplify and improve optional capabilities system
* Fix 'remove' dropdown not enabling replace button

= 3.4.4 - August 29th 2026 =
* Fix error when replacing single result
* WordPress 7.1 compatibility

= 3.4.3 - July 25th 2026 =
* Sanitise CSV exports
* Fix 'run action'

= 3.4.2 - May 31st 2026 =
* Better older PHP compatibility
* Improve UTF8 collation searching
* Improve WP 7.0 admin styling

= 3.4.1 - February 28th 2026 =
* Fix problem with export data

= 3.4 - February 14th 2026 =
* Include term description in searches

= 3.3.1 - January 16th 2026 =
* Fix replace all with regex
* Fix presets on page load
* Fix crash when adding a modification
* Fix missing source param from column context
* Add browser extension error detection
* Add mid-update cache clearing detection

= 3.3.0 - January 11th 2026 =
* Add a simple/advanced mode toggle
* Add delete confirmation dialog
* Improve case-sensitive search to properly handle emojis and multi-byte characters
* Improved client code
* Use PHP autoloading for better performance
* Bump minimum PHP to 7.4

= 3.2 - December 22nd 2025 =
* Add WP CLI functions
* Variety of small fixes and improvements
* Update for WordPress 6.9
* Bump PHP minimum to 7.2

= 3.1.2 - December 29th 2024 =
* Fix crash when loading from a preset with an 'includes any'

= 3.1.1 - November 23rd 2024 =
* Update for WordPress 6.7

= 3.1.0 - August 8th 2024 =
* Update for latest WP
* Fix export of regular expression result
* Switch to WP core translations
* See changelog.txt for more details
