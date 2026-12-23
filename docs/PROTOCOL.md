# How the app and the plugin talk

The plugin opens no port. The app reads through the Unraid API and changes things only through the web interface with a root session.

## Is the plugin there?

`installedUnraidPlugins` contains `raidboard.plg`. Then read the status file. An API key with the role `VIEWER` is enough:

```graphql
query { logFile(path: "raidboard.json", lines: 1) { content } }
```

`content` is one line of JSON. Hide `raidboard.json` in lists of log files.

## Status file

| Field | Meaning |
| --- | --- |
| `schema` | Format, currently `1`. New fields can appear at any time, so ignore unknown ones. A higher number means that old fields have changed: ask for an app update. |
| `version`, `unraid` | Version of the plugin and of Unraid |
| `time`, `interval` | Unix time of the last run and seconds between runs. If `time` is older than three intervals, treat the plugin as not running and go back to the app's own background check. |
| `features.<name>.state` | `ok`, `off`, `blocked`, `waiting`, `unavailable` or `error`, with an optional `reason`. `ok` can have one too: `boot_readonly` means that messages work but changes cannot be saved. Names: `push`, `smart`, `updates`, `discovery`. Show a function only if its state allows it, for each server separately. |
| `push.key` | Public VAPID key of the server, needed to subscribe. `null` until the app asks for it with the action `key`. |
| `push.levels` | Which levels Unraid hands over. If one is `false`, the user has to tick "Agents" under Settings, Notification Settings. |
| `push.devices[]` | `id`, `state` (`active`, `gone`), `level`, `last` (`time`, `outcome`, `status`) |
| `smart[]` | `name` as in `disks.ini`, `asleep`, `time` (when Unraid read the values), `health` (`ok`, `failed`, `null`), `attributes[]`, `nvme`. Raw values are text because they can be larger than 2^53. |
| `updates` | `checked` (when Unraid last looked, `null` = not since the start), `plugins[]` with `name`, `installed`, `available` (`null` = none) |

`time`, `last.time` and `checked` are Unix seconds.

## Changes

`POST /plugins/raidboard/include/action.php` with a signed-in session, form fields, and Unraid's CSRF token in both `csrf_token` and `raidboard_token`.

| `action` | Fields |
| --- | --- |
| `key` | None. Creates the key pair if there is none and answers with `key`. |
| `register` | `client`, `name`, `level` (`normal`, `warning`, `alert`), `ref`, `endpoint`, `p256dh`, `auth` |
| `test` | `client` or `id`. Answers with `outcome` and `status`. |
| `remove` | `client` or `id` |
| `setting` | `name` (`push`, `discovery`), `value` (`0`, `1`) |

Answer: `{"ok":true}` or `{"ok":false,"error":"invalid|unknown|too_many|busy|storage|boot_missing|damaged|crypto|internal|token|method"}`. A redirect to `/login` means that the session has ended.

- `client` is a random value of 16 to 64 characters (`A-Z a-z 0-9 _ -`) that the app creates once per server. Registering again with the same value replaces the old entry.
- The app finds itself in `push.devices` through `id` = first 16 hex digits of `SHA-256("raidboard-device:" + client)`.
- `ref` is any value of up to 64 characters of the same kind. It comes back in every message, so the app knows which server is meant.
- `endpoint`, `p256dh` and `auth` come from the push subscription. Accepted are `fcm.googleapis.com`, `updates.push.services.mozilla.com` and `ntfy.sh`.

If the phone's subscription changes, it has to register again, which needs a root session. If its own `state` is `gone`, tell the user.

## Messages

Web Push with `aes128gcm` (RFC 8291) and VAPID (RFC 8292). Decrypted content:

```json
{"v":1,"id":"…","time":1798063146,"server":"Tower","level":"warning","event":"…","subject":"…","text":"…","more":"…","link":"/Main","ref":"…"}
```

All texts are plain text. `test: true` marks a test message. The app should drop an `id` it has already shown and must not run any action because of a message.

## Finding the server

If switched on, the server announces `_raidboard._tcp` through mDNS with the port of the web interface and the TXT records `v=1` and `https=0|1`. Anyone in the network can send such an announcement, so treat it as a suggestion for the address field and never as proof of identity.
