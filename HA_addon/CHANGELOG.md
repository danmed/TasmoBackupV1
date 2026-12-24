## New interface

- Simpler, and made for phones too
- Follows your Home Assistant theme, light, dark or custom. Settings > Theme switches to fixed colors
- One page per device with its details, backups, edit and restore
- All 28 languages are on. They started as machine translations, please report what reads wrong
- Add one device by its address or name, IPv6 too
- The number of backups turns red at none and yellow at one or two
- Overdue and Never backed up filters show which devices need a look
- Back up all names the devices that failed
- Settings use switches and lists instead of typing Y or N, rarely used ones are under Advanced
- A switch turns MQTT off, and a button tests the broker login

## Changes

- The MAC address column starts hidden, unless you have saved your settings before. Settings > Show MAC address brings it back
- The Amount of Rows setting is gone, the list shows every device
- Scan results mark the devices you already have
- The menus need a browser from 2024 or newer
- 32-bit systems, armv7, armhf and i386, stay on 1.09
- With MySQL, make a copy of your database before you update

## Fixes

- The upgrade link of a Tasmota opens its upgrade page. Before, it started the upgrade at once
- Saving or adding a device works while all devices are being backed up
- An MQTT broker that stops answering no longer blocks scans and scheduled backups
- A range scan no longer ends early when many addresses fail at once
- MQTT discovery finds more than 87 devices, and works with brackets in the topic format
- A flood of MQTT messages no longer ends the scheduled run
- A device that keeps on sending no longer ends the scheduled run or fills the disk
- Devices that got a new address keep their own backups, they are matched by MAC, hostname and name
- A config is no longer restored to another device that now has the address
- Names given by hand stay on WLED and OpenBeken when name updates are off
- Works on networks with only IPv4, only IPv6, or both when one of them is broken
- Waits for a database that starts later
- Console and upgrade links now work for WLED and OpenBeken devices
- Scripts only run from the app's own files, so a device cannot add one to a page
- Saved passwords are no longer part of any page, only of the CSV export
