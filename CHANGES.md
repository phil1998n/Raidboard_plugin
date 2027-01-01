###2027.01.02
- The settings page names the apps for iPhone and Android, and explains that the list only shows phones with instant messages, which work on Android so far

###2026.12.30
- Planned shutdown and restart announcements are sent even while a container action is still running. All execution safety checks remain in place.
- A damaged notification device or key configuration no longer hides planned actions and function switches. Reset it only after confirmation and reconnect the phones.

###2026.12.28
- Improved reliability of planned actions and the status shown on the settings page
- Improved plugin removal

###2026.12.26
- Restart and shutdown: stricter checks of the array, and an announcement only counts for the plan exactly as it was announced
- If the settings cannot be read, no planned action runs. Saving a setting repairs the file
- Damaged plans can be removed on the settings page
- The settings page says when nobody can see an announcement, because warnings are switched off in Unraid
- A phone that connects again while a message is on its way stays connected

###2026.12.24d
- Planned actions: switching them off also counts for an action that is waiting for another one to end
- A restart or shutdown only happens at least ten minutes after an announcement that has worked. If the message fails, it is tried again
- Changing a plan that is switched off no longer switches it on
- Of several restarts and shutdowns at the same time only one is carried out
- Leaving out once always means the time that is shown
- A phone that is removed or changed while a message is on its way counts at once
- Removing the plugin ends what is still running

###2026.12.24c
- Unraid finds updates of the plugin by itself
- Link to the app

###2026.12.24b
- Installs only under its own file name, so that Unraid never lists it twice and the schedule always runs. An existing second entry is removed, settings are kept

###2026.12.24a
- First test version: instant messages, SMART values, plugin updates, optional announcement in the home network, dashboard tile
- History of processor, memory, temperatures and used space for a day, a week and eight weeks
- Fans, graphics cards and ZFS pools
- Planned actions: start, stop or restart containers, restart or shut down the server
- Raidboard symbol
- Messages also arrive when the boot drive is read-only or missing
