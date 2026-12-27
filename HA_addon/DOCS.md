# First steps
Start the app and open it from the sidebar. Press Add devices and scan a range
such as `192.0.2.1-255`, or type one address or name.

Tasmota devices can also be found through your MQTT broker. Turn on Use MQTT in
the settings of TasmoBackup, fill in the broker and press Test connection. For
the Mosquitto app the broker is `core-mosquitto`.

If your devices have a web password, enter it as Default password first.

Backups can go over MQTT too, see Backup methods in the settings. That is off by
default, the settings of a Tasmota have your Wi-Fi password in them and everybody
on the broker could read it.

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
| Switch off the access rules | The way back in when the rules under Settings > Advanced > Access lock you out, see Who can open it |

Changing the database starts with an empty list. The devices and backups of the
old one are not copied.

# Who can open it
Only administrators see TasmoBackup in the sidebar. Supervisor 2026.10.2 and
newer refuse everybody else, older ones only hide the entry.

The port under Network is off. When you set one, anybody who can reach it can
read the device passwords and restore configs, there is no login.

Other apps can reach TasmoBackup over the internal network of Home Assistant,
also without that port. To let only the sidebar in, open TasmoBackup from there,
go to Settings > Advanced > Access and turn on both rules. The address of the
sidebar and "Home Assistant, any version" are filled in already. This also closes
the port under Network.

Below them, from Supervisor 2026.10.4 on, Only allow these user groups makes
TasmoBackup look at the groups of the user as well, `system-admin` for
administrators. It cannot let in anybody whom Home Assistant refuses.

If a Home Assistant update ever locks you out, turn on the option Switch off the
access rules, restart the app and correct the rules. Then turn it off and restart
the app once more, only then the rules count again.

# When something does not work
Turn on Settings > Advanced > Debug log and look at the Log tab of the app. It
shows every request to a device, without the passwords.

Please report problems on [GitHub](https://github.com/danmed/TasmoBackupV1/issues).
