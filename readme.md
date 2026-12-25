# Djebel Cache

Makes a Djebel site faster for visitors who come back, and for the server. It works as soon as it is
installed; there is nothing to set up.

- **Browsers** keep a copy of each page and ask on every visit whether it changed. While it did not,
  the answer is a short "not modified" (304) with no page in it. A change shows on the next visit.
- **A proxy or a CDN** in front of the site may answer with a page it holds for up to 60 seconds, so
  most visits never reach PHP. Behind one, a change shows once those seconds pass.

The tag a browser asks with is made from the finished page, so a new theme, menu or plugin counts as a
change, just like an edited text.

## What is never shared

A proxy or a CDN is never allowed to hold these, so one visitor's page can't reach another:

- a page for a visitor who sent a cookie or signed in
- a page that starts a cookie, such as a session
- a request from a script on another site (one with an `Origin` header)
- the answer to a submitted form, which gets no cache headers at all

A request can also carry a header that changes the links of the page: `X-Forwarded-Host`,
`X-Forwarded-Port`, `X-Forwarded-Proto` or `X-Forwarded-Prefix`. The plugin names them in `Vary`, so a
proxy keeps a page made for such a request apart from the one everybody else gets. If your CDN ignores
`Vary`, have it drop these headers, or set `proxy_ttl` to 0.

A page that already has a `Cache-Control` header keeps it, and the plugin leaves it alone.

If your site shows different pages at the same address **without** a cookie, for example by country or
by the visitor's IP address, set `proxy_ttl` to 0.

## Options

In the site's `app.ini`, in the `[plugins]` section it already has:

```ini
; Seconds a proxy or a CDN may hold a page. 0 = never
djebel-cache.proxy_ttl = 60

; 0 switches the plugin's headers off
djebel-cache.http_cache_enabled = 1
```

## Hooks

Everything the plugin decides or sends can be changed from another plugin, under `app.plugin.cache.`:

| Hook | Kind | What it is for |
|---|---|---|
| `options` | filter | all the options, as one array |
| `is_cacheable` | filter | whether the page gets cache headers at all. The answer to a submitted form never does, so this filter isn't asked about it |
| `is_shareable` | filter | whether one copy may serve every visitor. `$ctx['personal_fields']` names what made the page personal. A page that starts a cookie or varies on anything (`Vary: *`) is never shared, whatever the filter says |
| `headers` | filter | the headers about to be sent: `ETag`, `Cache-Control`, `Vary`. An empty array sends none |
| `tag_content` | filter | what the tag is made from. Take out a part that differs on every visit, such as a clock; the visitor still gets the page as it is |
| `last_modified` | filter | the page's date, as a unix time. 0 sends none |
| `page_handled` | action | fires when the headers are set, with them and `is_not_modified`, whether the answer is a 304 |

`options` and `is_cacheable` run more than once for one page, so a listener gives the same answer each
time and does nothing slow there.

A listener that forgets to return, or returns something the hook can't use, never breaks the page.
With `options`, `is_cacheable`, `headers` and `tag_content` the plugin's own value stays, and a
`proxy_ttl` that is no number counts as 0. With `is_shareable` the answer is no, and with
`last_modified` no date is sent.

### One page with its own rule

The options filter runs for every page, so it can decide about a single one. Return only what you
change:

```php
Dj_App_Hooks::addFilter('app.plugin.cache.options', ['My_Plugin', 'filterCacheOptions']);

class My_Plugin
{
    public static function filterCacheOptions($options)
    {
        $req_obj = Dj_App_Request::getInstance();

        // The prices page differs by country, so no proxy may hold it
        if ($req_obj->requestUrlMatches('/prices')) {
            $options['proxy_ttl'] = 0;
        }

        return $options;
    }
}
```

For one option alone, Djebel's own filter for every option works too, such as
`app.core.filter.option_proxy_ttl`. The plugin's filter runs after it.

### A page with a clock

A clock makes the page different on every visit, so a browser would download it every time:

```php
Dj_App_Hooks::addFilter('app.plugin.cache.tag_content', ['My_Clock', 'ignoreClock']);

class My_Clock
{
    public static function ignoreClock($content)
    {
        // The clock's own element, e.g. <span class="clock">14:05</span>
        $content = preg_replace('#<span class="clock">[^<]*</span>#', '', $content);

        return $content;
    }
}
```

## Requirements

A djebel-app whose request class has `isClientCopyCurrent()`.
