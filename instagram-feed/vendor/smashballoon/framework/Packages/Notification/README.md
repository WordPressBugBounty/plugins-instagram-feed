# Notices

Add in-plugin notifications to your plugin.

### Usage

```php

use Smashballoon\Framework\Packages\Notification\Notices\SBNotices;

$sbi_notices = SBNotices::instance( 'instagram-feed-pro' );

```
Replace the `instagram-feed-pro` with your plugin slug.

### Add a notice

```php
$sbi_notices->add_notice( 'notice-id', 'notice-type', 'notice-args' );
```
notice-id: Unique ID for the notice.<br>
notice-type: Type of notice. Can be `error`, `warning`, `information`.<br>
notice-args: Array of arguments for the notice.

### Remove a notice

```php
$sbi_notices->remove_notice( 'notice-id' );
```

### Sample notice arguments

```php
array(
    'class' => 'notice notice-error',
    'id' => 'notice-id',
    'title' => array(
        'text' => 'Notice Title',
        'tag' => 'h3',
        'class' => 'notice-title',
    ),
    'message' => '<p>Notice message</p>',
    'priority' => 10,
    'dismissible' => true,
    'dismiss' => array(
        'class' => 'notice-dismiss',
        'icon' => 'https://www.example.com/icon.png',
        'tag' => 'button'
    ),
    'page' => array('instagram-feed'),
    'capability' => 'manage_options',
    'buttons' => array(
        array(
            'text' => 'Button Text',
            'class' => 'button button-primary',
            'id' => 'button-id',
            'url' => 'https://www.example.com',
            'target' => '_blank',
            'tag' => 'a',
        ),
    ),
    'buttons_wrap_start' => '<div class="notice-buttons">',
    'buttons_wrap_end' => '</div>',
    'icon' => array(
        'src' => 'https://www.example.com/icon.png',
        'alt' => 'Icon Alt',
        'wrap' => '<div class="notice-icon"><img {src} {alt}></div>',
    ),
    'wrap_schema' => '<div {class} {id}><div>{dismiss}</div>{icon}{title}{message}{buttons}</div>',
)

```

### Remote notices

Pass `'remote' => true` when any text in the notice comes from outside the plugin (a remote feed such as
`notifications.json` or `newuser.json`, or text another user can set, such as a page title). Notices added
with the group `marketing` count as remote too.

A remote notice renders with a stricter allowlist: no `v-*`, `:` or `@` attributes, button `tag` limited to
`a` or `button` (anything else becomes `a`), and the button `vue` and `data` keys are ignored. `message`,
`image`, `icon` and the button wraps also lose `style` and `data-*`; the notice's own `styles` and `data`
args, and its `wrap_schema`, keep them. A `title` or `message` given as an array may only use a `tag` the
remote allowlist has (else `h3` / `p`). Its markup gets `v-pre`,
so a Vue root it prints inside shows `{{ }}` as text. Notices already stored without the flag gain it the
next time `add_notice()` is called with it.

