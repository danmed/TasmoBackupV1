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
- It talks to devices over plain http, so their passwords cross your
  network unencrypted.
- MQTT discovery trusts the broker. With Automatically Add New Devices on,
  someone who can publish there can have the default Tasmota password sent
  to an address on your network. Use a login on the broker, and TLS if your
  devices can do it.
- Backups hold what the device config holds, including wifi and MQTT
  passwords. Protect the data directory like a password file.
  
