# 2.00.01

Michael Geiger found the security problem and many of the others, and sent the fixes. Thank you.

## Security

- A scan sent the device password to every address in the range. Now a scan only gives it to something that asks for a login the way a Tasmota or an OpenBeken does. If there was something in that range you do not trust, change the password

## New

- Backups and restores of a Tasmota over MQTT, for devices whose web server is off or cannot be reached. It is off by default. Settings > Backups > Backup methods sets the order of HTTP and MQTT and names the devices that cannot use one
- Settings > Advanced > Access can refuse everybody who does not come through the sidebar, such as other apps, and can look at the user group too. It is off by default. The option Switch off the access rules is the way back in

## Changes

- The theme keeps working in Home Assistant 2027.12, which no longer sends the header it used
- A restore to a device that is not in the list, or does not say who it is, asks first. Choose Restore again to do it anyway
- A device that still answers at its old address stays there when another one says to be it
- A backup that fails says why, on the page and in the log. One that had to do without the files of the device says so too
- A device that is listed by its name keeps it when a scan or a backup of all devices finds its address

## Fixes

- The lists of devices and backups keep their order again. Since 2.00.00 the devices lost it when the tab was closed, and the backups whenever the page was opened
- With Add new devices automatically on, a search lists what it found and which devices have a new address. It said 0 devices added when it had only changed an address
- The saved PIN of a WLED stays when a scan finds it again, and an old message on the broker no longer changes the saved password of a Tasmota
- An OpenBeken backup without its files no longer pushes out the last one that has them
- The row shows that a backup or a restore from its menu is running
- An address that cannot be one is refused, and an empty MQTT port means 1883
- The zip file of a download that was stopped no longer stays on the disk

# 2.00.00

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

## More in a backup

- WLED: LED maps, palettes and remotes
- OpenBeken: files, channel types, short name and flags
- Tasmota32: apps, display settings, Matter and more files next to the Berry scripts
- Settings > Advanced > Include device files turns the files off. It was called Include Berry scripts

## Changes

- The MAC address column starts hidden, unless you have saved your settings before. Settings > Show MAC address brings it back
- The Amount of Rows setting is gone, the list shows every device
- Scan results mark the devices you already have
- The menus need a browser from 2024 or newer
- An OpenBeken reboots after a restore
- The version of an OpenBeken is a number and its chip, as in 1.18.331(BK7231T)
- The page of a WLED asks for its settings PIN, a locked WLED takes a restore with it
- The log says what a backup had to leave out
- A warning comes before a Tasmota backup from before 9.1 goes to 16.1 or newer, the relays and buttons would be wrong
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
- A Tasmota that keeps other pages out has no console and upgrade links in the menu, they opened an empty page
- Tasmota 16.1 and WLED 16.1 work when they are listed by a full DNS name
- The startup command of an OpenBeken comes back with a restore, and chips with 64 pins take one
- A quote or a backslash in the startup command of an OpenBeken, or a space in the name of a Berry script, no longer fails the backup
- A script in a folder of a Tasmota32 no longer replaces the one of the same name in the main folder. Files in folders are left out now
- A WLED without room for the restored config keeps its own
- A config or a script that the Tasmota rejected is reported as failed, in every language
- Restored scripts no longer land in the folder that was open on the device
- MQTT discovery finds a Tasmota that has only a network cable
- Scripts only run from the app's own files, so a device cannot add one to a page
- Saved passwords are no longer part of any page, only of the CSV export

# 1.09.00

## Security

Please update.

Michael Geiger found these three problems, reported them privately and sent a patch. Thank you.

- A device could put a script into the interface through its name, version or address. All of them are escaped now
- The version a device reports could place a backup file outside the backup folder
- MQTT discovery sent the default Tasmota password to any address named in a message. It now only contacts private and link-local addresses, IPv4 and IPv6

We fixed these while working on his report.

- The database with your device and MQTT passwords could be downloaded from the web port
- Another web site could post to TasmoBackup through your browser
- Google Analytics is gone

## Check this after the update

If your devices have public IP addresses and you find them over MQTT, turn on Settings > Allow Public IP Addresses from MQTT Discovery. It is off by default.

## Fixes

- Add IPv6 device addresses
- Fix delete, edit and backup acting on the wrong device when two devices share an ip
- Fix an empty or non json WLED answer being stored as a good backup and pushing out real ones
- Fix backups of WLED 0.13.0 and 0.13.1, of WLED with no saved preset, and of WLED that is busy
- Fix one device with a broken status ending the whole Backup All run
- Fix ip scan missing Tasmota before 5.10.0, and naming 5.12.0 and older by their first letter
- Fix auto add asking each device for its status several times and then reporting it as not found
- Fix MQTT discovery never asking devices on a custom topic format
- Fix MQTT login failing with a long username and password
- Fix the scan page crashing when the MQTT broker is down
- Fix backups with Berry scripts never restoring on Tasmota 9.3 to 13.3
- Fix versions linking to the wrong Tasmota release
- Fix the export of an empty device list, and formulas in device names running in a spreadsheet
- Fix special characters in the MySQL password
- Fix console commands logging passwords with debug logging on
- Runs without warnings on PHP 7.3 and 8.0 to 8.5
