# How the app and the plugin talk

The plugin opens no port. The app reads through the Unraid API and changes things only through the web interface with a root session.

## Is the plugin there?

`installedUnraidPlugins` contains `raidboard.plg`. Then read the status file. An API key with the role `VIEWER` is enough:

```graphql
query { logFile(path: "raidboard.json", lines: 1) { content } }
```

`content` is one line of JSON. Hide `raidboard.json`, `raidboard-day.json`, `raidboard-week.json` and `raidboard-weeks.json` in lists of log files.

## Status file

| Field | Meaning |
| --- | --- |
| `schema` | Format, currently `1`. New fields can appear at any time, so ignore unknown ones. A higher number means that old fields have changed: ask for an app update. |
| `version`, `unraid` | Version of the plugin and of Unraid |
| `time`, `interval` | Unix time of the last run and seconds between runs. If `time` is older than three intervals, treat the plugin as not running and go back to the app's own background check. |
| `features.<name>.state` | `ok`, `off`, `blocked`, `waiting`, `unavailable` or `error`, with an optional `reason`. `ok` can have one too: `boot_readonly` means that messages work but changes cannot be saved. Names: `push`, `smart`, `updates`, `discovery`, `fans`, `gpu`, `zfs`, `history`, `schedule`. A name that is missing means that this version of the plugin does not have the function. Show a function only if its state allows it, for each server separately. |
| `push.key` | Public VAPID key of the server, needed to subscribe. `null` until the app asks for it with the action `key`. |
| `push.levels` | Which levels Unraid hands over. If one is `false`, the user has to tick "Agents" under Settings, Notification Settings. |
| `push.devices[]` | `id`, `state` (`active`, `gone`), `level`, `last` (`time`, `outcome`, `status`) |
| `smart[]` | `name` as in `disks.ini`, `asleep`, `time` (when Unraid read the values), `health` (`ok`, `failed`, `null`), `attributes[]`, `nvme`. Raw values are text because they can be larger than 2^53. |
| `updates` | `checked` (when Unraid last looked, `null` = not since the start), `plugins[]` with `name`, `installed`, `available` (`null` = none) |
| `fans[]` | `name`, `rpm`. A fan that has turned since the start stays in the list with `0` when it stops. |
| `gpu[]` | `name`, `asleep`, and if known `load` (percent), `memoryUsed`, `memoryTotal` (bytes), `temperature`, `fanPercent`, `fanRpm`, `power` (watts). For Intel, `load` is the share of the last minutes in which the graphics unit was awake. |
| `zfs` | `pools[]` with `name`, `state` as ZFS calls it, `size`, `used`, `free` (bytes), `fragmentation` (percent), `scan` (`type`, `state`: `running`, `paused`, `canceled`, `done`, `percent`, `errors`, `time`), `faulty` (number of devices that are not online), `errors` (`none`, `devices`, `data`). `cache` with `size`, `max`, `hitPercent`. |
| `schedule` | `zone` (time zone of the server) and `plans[]`: `id`, `action`, `target`, `time`, `days` or `date`, `enabled`, `next` (Unix time or `null`; up to ten minutes in the past if the action is late but will still run), `skipped` (the next time is left out), `last` (`time`, `outcome`: `done`, `skipped`, `failed`, `reason`) |

`time`, `last.time`, `scan.time`, `next` and `checked` are Unix seconds. `plans[].time` is the local time of the server.

## History

Three files, read in the same way as the status file: `raidboard-day.json` (every 5 minutes), `raidboard-week.json` (30 minutes) and `raidboard-weeks.json` (3 hours, eight weeks).

```json
{"schema":1,"step":300,"start":1798063200,"series":{"cpu":[null,12.5],"temp:disk1":[34,null]}}
```

Point `i` covers the `step` seconds from `start + i * step`. `null` means that nothing was measured, or that a disk was asleep. Names: `cpu`, `ram` (percent), `cpuTemp`, `temp:<disk>` (degrees Celsius), `use:array`, `use:<pool>` (percent used), `gpuLoad:<n>`, `gpuTemp:<n>` (`n` = position in `gpu[]`). Longer steps hold averages, for temperatures the highest value.

## Changes

`POST /plugins/raidboard/include/action.php` with a signed-in session, form fields, and Unraid's CSRF token in both `csrf_token` and `raidboard_token`.

| `action` | Fields |
| --- | --- |
| `key` | None. Creates the key pair if there is none and answers with `key`. |
| `register` | `client`, `name`, `level` (`normal`, `warning`, `alert`), `ref`, `endpoint`, `p256dh`, `auth` |
| `test` | `client` or `id`. Answers with `outcome` and `status`. |
| `remove` | `client` or `id` |
| `setting` | `name` (`push`, `discovery`, `history`, `schedule`), `value` (`0`, `1`) |
| `plan_save` | `id` (16 hex digits, chosen by the app; the same `id` replaces the plan), `job` (`container_start`, `container_stop`, `container_restart`, `shutdown`, `reboot`), `target` (name of the container, otherwise empty), `time` (`HH:MM`, server time) and either `days` (`1,2` with 1 = Monday) or `date` (`YYYY-MM-DD`). Optional `enabled` (`0`, `1`): without it a plan that is switched off stays off, except for a single one that has run. A container needs four minutes ahead, a restart or shutdown twelve |
| `plan_skip` | `id`, `value`: `1` leaves out the next time, `0` takes that back. Optional `next`: the `next` that was on the screen. If it no longer is the next time, the answer is `past` and nothing changes |
| `plan_enable` | `id`, `value` (`0`, `1`) |
| `plan_remove` | `id` |
| `plan_reset` | Removes all plans if their file is damaged. Does nothing otherwise |

Answer: `{"ok":true}` or `{"ok":false,"error":"invalid|unknown|too_many|busy|storage|boot_missing|damaged|crypto|internal|token|method|past|no_container|unknown_plan|too_many_plans|no_zone"}`. A redirect to `/login` means that the session has ended.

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
