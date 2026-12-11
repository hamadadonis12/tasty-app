# Setting up a kitchen computer or tablet for the restaurant portal

The portal rings when an order arrives, and rings again every 15 seconds until
someone accepts it. It also keeps the screen awake and flashes the browser tab.

## Why the first tap is needed

Browsers do not let a web page play sound until someone has touched it, so a
page cannot start ringing by itself after a restart. When the portal opens and
the browser is still holding sound back, an amber bar says so across the top:
**tap it once** at the start of the shift and sound stays on until the browser
is closed.

## Sound with no tap at all (recommended for a dedicated kitchen PC)

Start the browser with sound allowed from the start, in kiosk mode, so the
portal fills the screen, prints tickets without a dialog and rings without a
first tap.

Windows: make a desktop shortcut whose target is (one line):

    "C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe" --kiosk https://RESTAURANT_HOST --edge-kiosk-type=fullscreen --autoplay-policy=no-user-gesture-required --kiosk-printing

(or with Chrome: `"C:\Program Files\Google\Chrome\Application\chrome.exe" --kiosk https://RESTAURANT_HOST --autoplay-policy=no-user-gesture-required --kiosk-printing`)

Put the shortcut in the Startup folder (Win+R, `shell:startup`) so the portal
opens, signed in, when the PC starts. Use this only on the kitchen PC: the
setting allows every site in that browser window to play sound.

## Android tablets

Chrome on Android has no such setting: tap the amber bar once after the tablet
starts. Also keep the tablet plugged in, turn its volume up, and turn off
"Do not disturb" and battery saver for Chrome.
