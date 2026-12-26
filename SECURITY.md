# Security

## Reporting a problem

Please do not report security problems in a public issue. Use [private vulnerability reporting](https://github.com/phil1998n/Raidboard_plugin/security/advisories/new) instead. Only the latest version receives fixes.

## Design

- No open port, no permanent service, no own sign-in. A short script runs every five minutes and for each message, and every minute as long as an action is planned.
- Reading and changing are separate. Values are read through the Unraid API with its keys. Changes need a signed-in session of the web interface and Unraid's CSRF token.
- The status file holds measured values, the state of the functions and the planned actions with their times and the names of their containers. Everyone with an API key that may read logs can see it, so it contains no keys, no push addresses, no serial numbers and no phone names.
- The only outgoing connection goes to the push service of a registered phone. The three permitted services are fixed in the code, TLS is always checked and redirects are not followed.
- Messages are encrypted for the phone. The push service sees the time, the size in steps of 256 bytes, and which phone is meant.
- Planned actions come from a fixed list: start, stop or restart a container, restart or shut down the server. Planning needs a signed-in session. A restart or shutdown is announced at least ten minutes ahead, does not happen if the announcement failed or came too late, and does not happen during a parity check, a rebuild or a run of the mover, or if Unraid does not say clearly whether one is running. An announcement only counts for the plan as it was announced. If the settings cannot be read, no planned action runs. Every action is noted on the boot drive before it starts, so it cannot repeat itself, and written to the system log.
- Programs are started with fixed arguments and without a shell. Names of containers are checked first.
- No commands from outside, no changes to files of Unraid. The plugin itself downloads nothing. Updates come through Unraid's plugin manager from the branch `main` of this repository, and only when you or a setting of yours starts them.
- The plugin is one readable file. Every part is checked against its SHA-256 value and with PHP before the old version is replaced.

## Known limits

- Unraid runs every plugin with root rights. Install only the file from this repository.
- The private push key and the addresses of the phones are on the boot drive (`/boot/config/plugins/raidboard`). Backups of the boot drive contain them too. Do not share the drive in the network and keep its backups private. Someone with these files could send messages to the phones, but not read any.
- If you lose a phone, remove it under *Settings → Raidboard* and delete its API key.
- A server that has failed completely cannot send a message.
