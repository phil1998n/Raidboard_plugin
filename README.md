<img src="docs/icon.png" width="96" alt="">

# Raidboard plugin for Unraid

English | [Deutsch](README.de.md) | [Español](README.es.md)

Optional companion for the app Raidboard for [iPhone](https://github.com/phil1998n/Raidboard/tree/ios) and [Android](https://github.com/phil1998n/Raidboard). The app works without it.

[![Ko-fi](https://img.shields.io/badge/Ko--fi-support-FF5E5B?logo=kofi&logoColor=white)](https://ko-fi.com/phil1998n)

<p>
<img src="docs/images/en/plans.webp" width="32%" alt="Planned actions">
<img src="docs/images/en/history.webp" width="32%" alt="History">
<img src="docs/images/en/hardware.webp" width="32%" alt="Fans, graphics card and ZFS">
</p>
<img src="docs/images/en/unraid.webp" width="97%" alt="Settings page in Unraid">

<sub>The pictures show made-up data.</sub>

> Tested in a replica with Unraid's original web interface (7.2 to 7.4) and in use on a real server with 7.4.1. **On Android it needs the app from version 1.2 on: [download](https://github.com/phil1998n/Raidboard/releases/latest).** Older versions of the app ignore the plugin.

- **Instant messages (Android):** passes Unraid's notifications on to the phone, encrypted from end to end
- **SMART values** without waking a sleeping disk
- **Available plugin updates**, as found by Unraid's own check
- **History** of processor, memory, temperatures and used space for up to eight weeks
- **Fans, graphics cards and ZFS**
- **Planned actions:** start, stop or restart containers, restart or shut down the server
- **Find the server in the home network**, off by default
- **Tile** on the dashboard and a settings page in English, German and Spanish

It opens no port, runs no permanent service and changes no file of Unraid. More in [SECURITY.md](SECURITY.md). The interface for the app is described in [docs/PROTOCOL.md](docs/PROTOCOL.md).

## Install

1. In Unraid, search for *Raidboard* under *Apps* and install it. Or open *Plugins → Install Plugin*, paste this address and install:

   ```
   https://raw.githubusercontent.com/phil1998n/Raidboard_plugin/main/raidboard.plg
   ```
2. For instant messages, tick *Agents* under *Settings → Notification Settings*.
   Leave warnings switched on there, because a restart or shutdown is announced as a warning.
3. Get the app [Raidboard](https://github.com/phil1998n/Raidboard), on Android version 1.2 or newer, and connect it to your server. Everything the plugin adds is under *Settings → Raidboard plugin* in the app.

Requires Unraid 7.2 or newer. Unraid finds updates by itself. Installing over an older version keeps the settings, removing the plugin deletes them.

## Build and test

```
python3 build.py 2026.12.26           # writes raidboard.plg
php tests/unit.php
bash tests/sim/all.sh raidboard.plg   # needs Docker
```

## Support

The plugin and the app are free and have no ads. If you like them, you can buy me a coffee on **[Ko-fi](https://ko-fi.com/phil1998n)**.
It is voluntary and unlocks nothing: every feature is free.

## License

[GPL-3.0-only](LICENSE), Copyright (C) 2026 Philipp Niebler. Unraid® is a registered trademark of Lime Technology, Inc. This project is not affiliated with Lime Technology.
