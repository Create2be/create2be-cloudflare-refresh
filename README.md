# Create2be – Cloudflare and WP-Optimize refresh

**[⬇ Download the plugin (ZIP)](https://github.com/Create2be/create2be-cloudflare-refresh/releases/latest/download/create2be-cloudflare-refresh.zip)** — do not use the green **Code** button, which does not provide an installable version.

Purges the WP-Optimize and Cloudflare caches as soon as public content is published, updated or removed.

**Version** 1.0.2 · **WordPress** 6.7 or later · **PHP** 7.4 or later

## Installation

1. Download the ZIP with the link above.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**.
3. Select the ZIP, install it, then activate the plugin.

Do not use GitHub's **Code → Download ZIP** button: the folder it contains has a different name, and WordPress would install it as a separate plugin.

To update, upload the new ZIP over the previous version. WordPress does not announce new versions: use **Watch → Custom → Releases** on GitHub to be notified.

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

## Automated tests

[GitHub Actions](https://github.com/Create2be/create2be-cloudflare-refresh/actions) tests the plugin every week, and on every code change, with the current versions of WordPress, WP-Optimize and Cloudflare, as well as with the upcoming version of WordPress.

The admin notices are currently in French only.

## License

[GPL v2 or later](LICENSE). Provided without warranty.

Developed by [Create2be](https://create2.be). Independent project, not affiliated with Cloudflare or WP-Optimize.
