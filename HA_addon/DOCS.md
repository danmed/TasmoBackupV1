# First steps
Start the app and open it from the sidebar. Press Add devices and scan a range
such as `192.0.2.1-255`, or type one address or name.

Tasmota devices can also be found through your MQTT broker. Turn on Use MQTT in
the settings of TasmoBackup, fill in the broker and press Test connection. For
the Mosquitto app the broker is `core-mosquitto`.

If your devices have a web password, enter it as Default password first.

# Backups
TasmoBackup looks at 8 minutes past every hour which devices are due. A device
gets a new backup when its last one is older than Back up every, 23 hours unless
you change it. Keep for and Keep at most delete old ones, locked backups stay.

The backups are part of the data of this app, so a Home Assistant backup has
them too. Home Assistant stops TasmoBackup while it copies the data, and starts
it again afterwards. A device whose backup was running at that moment gets a new
one within the hour.

# Options

| Option | |
|---|---|
| Database | `sqlite` keeps everything in one file and needs nothing else. `mysql` is for a MySQL or MariaDB server |
| Database name | The name on the MySQL server. Leave it as it is for sqlite |
| MySQL server, user, password | Only for `mysql`. The MariaDB app is `core-mariadb` |

Changing the database starts with an empty list. The devices and backups of the
old one are not copied.

# Who can open it
Only administrators see TasmoBackup in the sidebar. Supervisor 2026.10.2 and
newer refuse everybody else, older ones only hide the entry.

Other apps cannot open it over the internal network of Home Assistant.

The port under Network is off. When you set one, anybody who can reach it can
read the device passwords and restore configs, there is no login.

# When something does not work
Turn on Settings > Advanced > Debug log and look at the Log tab of the app. It
shows every request to a device, without the passwords.

Please report problems on [GitHub](https://github.com/danmed/TasmoBackupV1/issues).
