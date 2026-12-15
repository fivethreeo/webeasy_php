# Webeasy PHP deployment

When asked to deploy or configure the shared PHP site, ask for missing details
in chat rather than sending the user to a web UI. Reuse a saved project and SSH
target when they match the request. Confirm the destination when it is unclear,
and distinguish SSH deployment from creating a manual-install archive.

Use the commands in the README. Keep passwords out of chat and command
arguments; have the user supply them locally via stdin when needed. Set up S3
backups only when explicitly requested.
