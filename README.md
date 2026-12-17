# ZuidWest Webapp

The ZuidWest Webapp plugin seamlessly integrates the [Progressier PWA](https://progressier.com/) into a WordPress website. This integration includes a manifest, an options/settings page in the WordPress admin dashboard, and the capability to send push notifications upon the publishing or updating of posts.

## Features

- **Manifest Integration**: Incorporates a link to the manifest within the theme, configurable via user-defined settings.
- **Options Page**: Provides a dedicated page in the WordPress admin dashboard for managing the plugin's settings.
- **Push Notifications**: Enables sending of push notifications whenever a post is published or updated. A push is due about a minute after it is queued and is sent by the first cron run after that, if the post is still published and the notification filter, which defaults to the post's Pushbericht switch, still allows it.
- **Push Analytics**: Includes a dashboard widget that displays articles that have been pushed and the amount of push notifications sent in the last 7 days.

## Installation

1. Download the plugin files.
2. Upload the plugin files to the `/wp-content/plugins/` directory.
3. Activate the plugin through the 'Plugins' screen in WordPress.
4. Access the 'ZuidWest Webapp' screen under Options to configure the plugin.
5. Optionally, integrate the filters into your theme.

## Choosing What Gets Pushed

Posts get a Pushbericht switch (Ja/Nee) in the Summary panel of the block editor, shown only to users who can edit other people's posts. It is stored in the `push_post` post meta. When it is on, publishing or updating the post queues a push. Once the plugin records a successful push, later updates skip it.

## Integrating in Your Theme

This plugin offers two filters. `zw_webapp_send_notification` decides whether a push notification is sent; it gets the Pushbericht switch as its default, so you only need it to override that. The filter runs on post saves and is checked again when a queued push is processed, including in cron. Use stored data such as post meta rather than relying on the current request or user. The `zw_webapp_title` filter allows customization of the notification title, which defaults to 'Nieuws'. This filter can be overridden to display, for instance, your site's name or the post's category.

## Usage

1. **Setting Up the Manifest**: Go to the 'ZuidWest Webapp' options page in the WordPress admin dashboard to configure the necessary settings.
2. **Push Notifications**: Enable debugging and confirm that your posts are set to trigger push notifications upon publishing or updating. The options page then lists the latest push debug messages (at most 50) below the settings.
3. **Disable debugging**: Once everything is set, disable debugging. This also deletes the debug messages.
