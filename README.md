# Raidboard plugin for Unraid

English | [Deutsch](README.de.md) | [Español](README.es.md)

Optional companion for the Android app [Raidboard](https://github.com/phil1998n/Raidboard). The app works without it.

> **Test version.** It has been tested in a replica with Unraid's original web interface (7.2 to 7.4), not yet on a real server. The app cannot connect phones to it yet.

- **Instant messages:** passes Unraid's notifications on to the phone, encrypted from end to end
- **SMART values** without waking a sleeping disk
- **Available plugin updates**, as found by Unraid's own check
- **Find the server in the home network**, off by default
- **Tile** on the dashboard and a settings page in English, German and Spanish

It opens no port, runs no permanent service and changes no file of Unraid. More in [SECURITY.md](SECURITY.md). The interface for the app is described in [docs/PROTOCOL.md](docs/PROTOCOL.md).

Requires Unraid 7.2 or newer. For instant messages, tick *Agents* under *Settings → Notification Settings*.

## Build and test

```
python3 build.py 2026.12.23            # writes dist/raidboard.plg
php tests/unit.php
bash tests/sim/all.sh dist/raidboard.plg   # needs Docker
```

## License

[GPL-3.0-only](LICENSE), Copyright (C) 2026 Philipp Niebler. Unraid® is a registered trademark of Lime Technology, Inc. This project is not affiliated with Lime Technology.
