# Camera operations

## Add an ONVIF camera

1. Open **Camera Fleet** and choose **Add camera**.
2. Enter the device service URL, for example
   `http://192.0.2.10:80/onvif/device_service`, and any required credentials.
3. Probe the endpoint. BigBrotha retrieves device information, network details,
   and available RTSP profiles.
4. Review the resulting draft. Confirm the address, ports, credentials, stream
   paths, and capabilities before saving.
5. Run stream diagnostics and inspect the preview for the intended profile.

The URL is a direct device endpoint. Camera discovery does not require multicast,
but the application container must have routed access to the camera network.
Devices can support ONVIF information requests without exposing every optional
media or network-interface operation.

## Add an RTSP-only camera

Choose RTSP-only mode in the new-camera dialog. Enter the camera address, RTSP
port, stream path, transport, and credentials. Save the camera, refresh its saved
endpoint, and run diagnostics. ONVIF is not required for this workflow.

Use the live stream path for wall playback and the recording path for capture.
They can refer to different profiles. If a recording path is not set, it defaults
to the live path.

## Edit credentials and profiles

Saved passwords are never loaded into the editor. Leave the password field blank
to retain the existing value, or enter a replacement to rotate it. **Show** reveals
only the replacement currently entered in the form.

Refreshing profiles preserves matching saved diagnostic and preview information.
Discovered stream URLs omit embedded usernames and passwords. Device error
messages redact credential-bearing URLs and sensitive query values.

Changing an active profile, transport, or compatibility setting can reload the
shared relay source and briefly interrupt its readers.

## Diagnostics and previews

Diagnostics use ffprobe to inspect the stream and FFmpeg to capture a preview.
The configured transport is tried first; supported fallback behavior can use TCP
or an active relay when a camera rejects another direct reader.

Check the source codec, resolution, frame structure, and transport reported for the
selected profile. H.264 streams with detected B-frames require compatibility
transcoding for WebRTC. An unprobed profile may need fresh diagnostics before
BigBrotha can choose the appropriate delivery mode.

Previews are stored under `storage/app/private/cameras/{id}/previews` and served
through authenticated routes. Background work refreshes thumbnails periodically;
missing or invalid preview files display a placeholder.

## Configure recording

Choose **Off**, **Continuous**, or **Motion** for each camera. Set the recording
profile and retention period before enabling capture.

For motion recording, paint the detection mask and configure the trigger threshold,
pre-roll, and post-trigger durations. Use the live motion preview to assess the
latest detector decision. An active recording event can remain open during its
post-trigger period after immediate motion stops.

Recorders reuse shared relay sources. Closed buffer segments are processed in
bounded batches; deferred segments remain available for subsequent scheduler
ticks. A temporary upload or source failure can delay publication without making
an otherwise healthy application container unhealthy.

Use **Recordings** to filter clips, inspect capture results, play available footage,
and download files. **Timeline Review** aligns footage from multiple cameras and
preserves capture gaps. A camera's retention policy removes expired durable clips
and associated review assets.

See [recording storage](recording-storage.md) for local and SMB storage behavior.

## Build a live wall

For a single camera, choose **Copy camera link** in its Camera Fleet row. The
stable `/cameras/{id}/live` link opens a minimal live player with audio and
fullscreen controls, without requiring a wall assignment. Viewers must sign in;
after login they return to that camera. Disabled, deleted, or non-RTSP cameras
return 404. The link contains no camera credentials or media access tokens.

Open **Wall Tiles** to create or select a named wall, arrange its tiles, and assign
cameras. Open **Live Wall** to watch the layout. Camera focus mode expands one feed;
Escape restores the grid. Audio and wall-switching controls remain in the wall dock.

On a scrolling wall, cameras start as their tiles approach the screen. A tile
that moves out of view stays connected for 30 seconds so you can scroll back.
The camera you are listening to stays connected while you scroll. A new tile
may take a moment to show its first frame, especially when you scroll quickly.
This only affects viewing. Camera recording policies continue independently.

In the single-camera player, you can change the audio selection while paused.
Press Play to resume with that selection.

A successful HTTP connection does not establish WebRTC media reachability.
Browsers also need the configured ICE TCP/UDP port, and the relay must reach the
camera. See [deployment constraints](known-issues-and-constraints.md).

### Add a camera to your phone's Home Screen

Open the copied camera link on your phone and sign in so the camera's live page
is visible before adding it. Expand **Add to Home Screen** below the feed for
instructions, or use **Install camera shortcut** when the browser offers it.

- **iPhone / iPad:** In Safari, tap **Share → Add to Home Screen**. Keep
  **Open as Web App** enabled if shown, then tap **Add**.
- **Android:** In Chrome, open the menu and choose **Install and create shortcut**
  or **Add to Home screen**, then **Install** or **Create shortcut** and confirm.

Each camera has its own manifest identity, name, and launch URL, so you can add
multiple cameras separately. A shortcut still requires authentication and returns
to its camera after login. Use HTTPS for browser installation support. Existing
shortcuts created with the general app manifest may need to be removed and added
again from the camera page. Live footage is not cached for offline playback.

The shortcut icon uses the latest saved camera preview, without connecting to
the camera for a fresh capture. The installation guide shows the selected image
and capture time. Missing, invalid, or unreachable previews use the BigBrotha icon.
The complete frame is fitted onto a padded dark square for iPhone and Android.
Phone icons are installation snapshots; updating an existing icon may require
removing and adding the shortcut again. The phone can retain that saved icon
even when you are signed out.

Generated PNGs remain in private local storage under each camera's
`shortcut-icons` directory, with the three newest revisions retained. Their
routes require an authenticated operator, including when fetched during
installation. An expired cached revision falls back to the BigBrotha icon.

The camera manifest requires the operator session; its link uses
`crossorigin="use-credentials"` so browsers include that session when fetching it.
Its scope is limited to that camera's directory. Login may show browser controls
while outside that scope; returning to the camera restores the standalone view.

References: [Apple Home Screen instructions](https://support.apple.com/guide/iphone/open-as-web-app-iphea86e5236/ios),
[Chrome installation instructions](https://support.google.com/chrome/answer/9658361?co=GENIE.Platform%3DAndroid&hl=en),
[manifest identity](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Manifest/Reference/id),
and [authenticated manifest loading](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Attributes/crossorigin#web_manifest_with_credentials).

## Routine troubleshooting

```sh
docker compose ps
docker compose logs --tail=100 app background relay
docker compose exec app php artisan relay:status
```

Include the same Compose override files used to start the installation. Check camera
credentials, routing, source availability, and codec compatibility before changing
application settings. Do not include credentials, private footage, or unredacted
logs in support requests.
