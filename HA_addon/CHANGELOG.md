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
