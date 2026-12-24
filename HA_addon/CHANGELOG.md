## New interface

- Simpler, and made for phones too
- Follows your Home Assistant theme, light, dark or custom. Settings > Theme switches to fixed colors
- One page per device with its details, backups, edit and restore
- The number of backups turns red at none and yellow at one or two
- Overdue and Never backed up filters show which devices need a look
- Back up all names the devices that failed
- Settings use switches and lists instead of typing Y or N, rarely used ones are under Advanced
- A switch turns MQTT off, and a button tests the broker login

## Changes

- New installs start with the MAC address column hidden. Settings > Show MAC address brings it back
- The Amount of Rows setting is gone, the list shows every device
- Scan results mark the devices you already have
- The menus need a browser from 2024 or newer
- 32-bit systems, armv7, armhf and i386, stay on 1.09
- With MySQL, make a copy of your database before you update

## Fixes

- Works on networks with only IPv4, only IPv6, or both when one of them is broken
- Waits for a database that starts later
- Console and upgrade links now work for WLED and OpenBeken devices
- Scripts only run from the app's own files, so a device cannot add one to a page
