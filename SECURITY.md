# Security

## Reporting a problem

Please report it privately. On GitHub open the Security tab and choose
"Report a vulnerability". Don't open a public issue for it.

Tell us

- the TasmoBackup version, and whether you run it as a Home Assistant app,
  in docker or on your own web server
- what an attacker needs, for example access to the web port, the MQTT
  broker or a device on the network
- the steps to reproduce it, and a patch if you have one

We agree with you on when to publish, and credit you in the changelog
unless you'd rather not be named.

## Supported versions

Only the latest release gets fixes. Please check that the problem is still
there before you report it.

## What TasmoBackup does not protect against

These follow from how the app and the devices work. Reports about them are
welcome if you have a way to improve them.

- TasmoBackup has no login. Anyone who can open the web port can use it,
  read the device passwords and restore configs. Keep the port off the
  internet. In Home Assistant, leave the port unset and use the sidebar.
  Behind a proxy with a login, turn on the rules under Settings > Advanced >
  Access. They are off by default.
- It answers to any host name. A hostile web page can point a name of its
  own at the address of TasmoBackup (DNS rebinding) and then use it through
  your browser, if the browser lets public pages reach your network. A login
  in front of the web port stops that. The Home Assistant app is not
  affected as long as its port is unset.
- Other pages can show TasmoBackup in a frame, dashboards need that.
- It talks to devices over plain http, so their passwords cross your
  network unencrypted.
- A scan sends the default password to whatever asks for a login the way a
  Tasmota or an OpenBeken does. Something else that asks the same way gets it
  too.
- A scan stores the default password with every device it adds, also when the
  device did not ask for one. A backup or a restore sends the saved password to
  the address in the list, even when something else has that address by now.
- With backups over MQTT, which are off by default, the settings of a device go
  through the broker, with all passwords in them. So does the MQTT password that
  starts the transfer, which is the one of TasmoBackup itself unless you enter
  another one. Whoever may read those topics sees them.
- MQTT discovery trusts the broker. With "Add new devices automatically" on,
  someone who can publish there can have the default Tasmota password sent
  to an address on your network. Use a login on the broker, and TLS if your
  devices can do it.
- Backups hold what the device config holds, including wifi and MQTT
  passwords. Protect the data directory like a password file.
  
