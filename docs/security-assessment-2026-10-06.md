# Credential exposure found on 6 October 2026

The review found a plaintext camera password in repository history. The findings
below describe the installation at the time of the review. Verify rotation
separately before publishing or sharing history.

Gitleaks scanned 109 commits and flagged eight encrypted camera passwords in the deleted `database/seeders/data/CurrentCameraWallSeed.php`, commit `9a06856960`. Further inspection found a plaintext RTSP password embedded in `probe_message` at historical line 1088. The plaintext value is not reproduced here.

A follow-up exact-value scan of all 1,911 reachable Git blobs found the same plaintext credential in **10 distinct historical file versions across three files**. In addition to the seed, it appears in `tests/Feature/CameraFleetManagerTest.php` and `tests/Feature/RtspStreamDiagnosticsServiceTest.php`, confirmed in commit `f4b4836` and still present in `12e1986`. Commit `a66a582` removes those test occurrences; the seed was removed in `1046542`. Those removals do not erase earlier history. The initial report identified the seed occurrence only; this expanded scan corrects that scope.

A read-only hash comparison against the running application's eight configured cameras found **seven matches**. This establishes continued configuration reuse; the audit did not attempt authentication to the devices. Rotate the affected device credentials and update BigBrotha and any other camera consumers together. Removing a file from the current tree does not revoke a password or remove it from old commits, clones, backups, or published artifacts. Git history was not rewritten or force-pushed.

See [security policy](../SECURITY.md) for reporting and deployment guidance.
