Changelog
=========

0.1.0 (Unreleased)
------------------

> Federation needs guest access, HTTPS on the public domain, pretty URLs and a working queue: check them before enabling it

- Chg: Requires HumHub 1.20
- Enh: First release: connects HumHub to the Fediverse (Mastodon, Lemmy and others) through ActivityPub
- Enh: Profiles visible to guests can be followed from the Fediverse with an `@user@domain` handle
- Enh: Users opt in to publish their public profile posts (with images and files, edits and deletions)
- Enh: Name, bio, avatar and banner changes are sent to the remote followers
- Enh: Remote replies and likes become HumHub comments and likes, on posts and on comments
- Enh: Users follow Fediverse accounts by handle; their public posts appear in the dashboard
- Enh: Likes and comments on remote posts are sent back to their authors
- Enh: Remote posts show their favourite and boost counts and a link to the original
- Enh: Mastodon custom emoji are shown, and trailing hashtags of remote posts become topics
- Enh: Remote edits and deletions of posts and comments also apply on HumHub
- Enh: Lemmy-family communities can be joined and mirrored into a Space
- Enh: The remote follow button of Mastodon and similar servers works with this site
- Enh: Remote accounts are read-only users without email, in a "Remote Users" group chosen in the settings
- Enh: Remote users' profiles link to the original account and show its real follower counts
- Enh: A "Fediverse" page in the account settings: handle, publishing, followed accounts
- Enh: Administration: federation on/off, domain blocklist, statistics and an optional activity log
- Enh: Signed and verified requests, guarded remote fetches and a rate-limited inbox
- Enh: Console commands for the status, the instance actor and the cleanup of unused remote users
