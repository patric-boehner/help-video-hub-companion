# Help Videos

Shows a site's training videos inside its WordPress dashboard. The videos are managed
somewhere else, on a hub site running
[Help Videos Manager](https://github.com/patric-boehner/help-video-hub), and this plugin
fetches the list meant for this site and plays it.

There is nothing to manage here. Whoever runs the hub adds, removes and reorders
videos, and this site follows along.

## Requirements

- WordPress 6.0 or newer
- PHP 7.4 or newer
- An access key from the hub

## Install

1. Download `help-video-hub-companion.zip` from the
   [latest release](https://github.com/patric-boehner/help-video-hub-companion/releases/latest).
   Use that file, not GitHub's green "Code → Download ZIP" button. That one names the
   folder differently, and updates won't work properly afterwards.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip and
   activate **Help Videos**.
3. Go to **Settings → Help Videos**, paste the access key from the hub and save.
4. Use **Test connection** to check it worked.

The videos are under the **Help Videos** menu in the dashboard, for anyone who can edit
posts. Only administrators can see the settings.

## Which hub it talks to

The hub's address is built into the plugin, so a site only needs its access key. There
is no address to enter.

**If you run your own hub, you need to replace that address with yours.** The one that
ships in the plugin is the author's hub, and your keys won't work there. Add this to
each site's `wp-config.php`, which takes precedence over the built-in address:

```php
define( 'HVH_COMPANION_HUB_URL', 'https://your-hub.example.com' );
```

The same line points a single site at a staging or local hub.

If you'd rather build your own address in, change `HVH_COMPANION_DEFAULT_HUB_URL` in
`help-video-hub-companion.php` in your own copy of the plugin. Updates from this
repository's releases would put the original address back, so only do that if you
release your copy yourself.

The address has to start with `https://`, because the key is sent with every request.

You can keep the key out of the database the same way, which is handy if you set sites
up with a script:

```php
define( 'HVH_COMPANION_API_KEY', 'the-key-from-the-hub' );
```

If the hub sits behind a browser password prompt, the settings page will notice and ask
for that username and password. The password is stored encrypted.

## How it stays current

The video list is fetched from the hub and kept for an hour, so a change on the hub can
take up to an hour to appear. **Refresh videos** on the settings page fetches it straight
away.

If the hub can't be reached, the site keeps showing the last list it received, so the
page doesn't go empty during an outage.

## Updates

New versions arrive through the normal WordPress **Updates** screen, the same as any
other plugin, so tools that manage updates across many sites will see them too. They
come from this repository's releases, not from WordPress.org.

## What it will and won't load

Videos are shown in an iframe, and only from a short list of known video hosts: Loom,
YouTube, Vimeo, Bunny Stream, WordPress.tv and VideoPress. Anything else the hub sends
is ignored. This means that even if a hub were compromised, it couldn't put an
arbitrary page inside your dashboard.

## For developers

- `hvh_companion_allowed_embed_hosts` filters the list of allowed video hosts.
- `hvh_companion_allowed_thumbnail_hosts` filters the list of allowed thumbnail image hosts.
- `hvh_companion_menu_position` moves the Help Videos menu item.
- `hvh_companion_iframe_sandbox` adds a `sandbox` attribute to the player iframe.

Deleting the plugin removes everything it stored: the key, the saved video list and
its settings.

## License

GPL-2.0-or-later
