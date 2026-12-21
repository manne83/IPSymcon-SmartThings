# SmartThings for IP-Symcon

IP-Symcon 9.0 module for Samsung SmartThings. It brings Samsung devices such as
TVs, soundbars, washers, dryers, refrigerators, dishwashers, air conditioners
and sensors into IP-Symcon.

Version 0.1 is an early release. It has been checked syntactically and with a
simulated Symcon environment, but not yet against a real SmartThings account.

## Current feature set

- OAuth login with automatic access-token refresh (access token 24 hours,
  refresh token 30 days)
- Optional personal access token for a quick test (valid for 24 hours only)
- Automatic device discovery, one dummy instance per device
- All reported values become variables with a matching profile where possible
- Switching: on/off, brightness, volume, mute, input source, TV channel,
  playback, air-conditioner mode and fan mode, cooling set point
- Read-only switch to block all commands
- Increasing retry delay after communication failures

Values are polled from the SmartThings cloud (default every 60 seconds).
Push events from SmartThings are not supported yet.

## Installation and first test

1. Add this repository to **Module Control** in IP-Symcon.
2. Make sure **Symcon Connect** is active; it provides the redirect address.
3. Create a **SmartThings** instance.
4. Click **Show redirect URL** and note the address.
5. Create an OAuth-In app in the SmartThings Developer Workspace (via the
   SmartThings CLI) with this redirect URL and the scopes `r:devices:*`,
   `w:devices:*`, `x:devices:*` and `r:locations:*`.
6. Enter the client ID and client secret in the instance and apply the changes.
7. Click **Show Samsung login link**, open the link, sign in with your Samsung
   account and allow access.
8. Click **Test connection and find devices**.
9. Enable **Active** and apply the changes.

For a quick test without an OAuth app, enter a personal access token from
`account.smartthings.com/tokens` and enable **Active**. It stops working after
24 hours.

## Reliability notes

The access and refresh tokens are kept as non-visible instance attributes. The
client secret stays an IP-Symcon property. After communication errors the wait
time increases up to 15 minutes instead of retrying continuously.

Do not post screenshots or debug logs without removing client secrets, tokens,
account names and device IDs.

## Disclaimer

The SmartThings interface can change, and Samsung may restrict API access or
introduce usage plans. This project is not affiliated with or endorsed by
Samsung. See [`NOTICE.md`](NOTICE.md).
