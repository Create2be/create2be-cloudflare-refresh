# Create2be – Cloudflare and WP-Optimize refresh

**[⬇ Download the plugin (ZIP)](https://github.com/Create2be/create2be-cloudflare-refresh/releases/latest/download/create2be-cloudflare-refresh.zip)** — do not use the green **Code** button, which does not provide an installable version.

Purges the WP-Optimize and Cloudflare caches as soon as public content is published, updated or removed.

**Version** 1.1.0 · **WordPress** 6.7 or later · **PHP** 7.4 or later

## Installation

1. Download the ZIP with the link above.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**.
3. Select the ZIP, install it, then activate the plugin.

Do not use GitHub's **Code → Download ZIP** button: the folder it contains has a different name, and WordPress would install it as a separate plugin.

## Updates

From version 1.1.0, new versions appear in **Dashboard → Updates** like any other plugin, and in tools that rely on WordPress update data, such as MainWP. The plugin must be active.

To go from an earlier version to 1.1.0, upload the new ZIP over the previous version. With MainWP, use **Install Plugins → Upload .zip file** and select **Overwrite existing version**.

The site reads a small file attached to the latest GitHub release, when WordPress checks for updates. The plugin sends neither the site address nor any other information about the site; as with any request, GitHub sees the server's IP address. A new version can take up to 12 hours to appear: use **Check again** on the Updates page to see it sooner.

## Background

On a site with two cache layers, an updated page can keep showing its old version. Purging only one cache is not enough: if Cloudflare is purged before WP-Optimize, it may fetch the old page from the server again.

The plugin therefore purges both caches, always in the same order, whatever the role of the person publishing.

## How it works

A purge is triggered when:

- public content is published, updated, unpublished or deleted;
- a Theme Builder template or a Divi Library item changes;
- a venue or organizer from The Events Calendar changes;
- a public category or tag is updated or deleted;
- a menu is updated.

It runs once, at the end of the request, when all fields have been saved. Drafts and revisions do not trigger it.

The plugin reads the Cloudflare API response to check that the purge succeeded. If it fails, or if a setting is missing, a notice tells administrators why and lets them run the purge again.

## Setup

1. Install and activate [WP-Optimize](https://wordpress.org/plugins/wp-optimize/) and [Cloudflare](https://wordpress.org/plugins/cloudflare/).
2. Connect the Cloudflare plugin to your account.
3. In that plugin, enable automatic cache purging (or APO).

No other setting is required. The plugin does not store any Cloudflare credentials: it uses the official plugin's connection.

## Limitations

- **Both plugins are required.** If either one is missing, the notice stays on screen.
- **The purge is complete.** The entire Cloudflare zone cache is cleared, not just the updated page. On a busy or frequently updated site, assess the effect on server load.
- Widgets, theme options and comments do not trigger a purge.

## For developers

Use the `c2b_cloudflare_refresh_post_type` filter to include or exclude a post type:

```php
add_filter( 'c2b_cloudflare_refresh_post_type', function ( $relevant, $type ) {
	return 'my_type' === $type ? false : $relevant;
}, 10, 2 );
```

Uninstalling the plugin removes the only option it stores.

## Changelog

- **1.1.0**: new versions are offered in WordPress and MainWP.
- **1.0.2**: previous version.

## Automated tests

[GitHub Actions](https://github.com/Create2be/create2be-cloudflare-refresh/actions) tests the plugin every week, and on every code change, with the current versions of WordPress, WP-Optimize and Cloudflare, as well as with the upcoming version of WordPress.

The admin notices are currently in French only.

## Publishing a new version

1. Change `Version` in `create2be-cloudflare-refresh.php`, and `Tested up to`, `Requires at least` or `Requires PHP` if needed. Update this README.
2. Push to `main` and wait for the tests to pass.
3. Publish a GitHub release whose tag is the bare version number. Do not mark it as a pre-release.

The release workflow then attaches the ZIP and `update.json`, which announces the version to the sites. Every site with the plugin will be offered this version: test it on a staging site first. If a release is faulty, publish a corrected version with a higher number.

## License

[GPL v2 or later](LICENSE). Provided without warranty.

Developed by [Create2be](https://create2.be). Independent project, not affiliated with Cloudflare or WP-Optimize.
