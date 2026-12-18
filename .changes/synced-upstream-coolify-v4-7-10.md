---
type: changed
---
Synced the upstream Coolify changes from v4.7.5 to v4.7.10 (SADP-Docker 4.7.10-sadp)
  - The nginx site of the `coolify` image now comes from the serversideup/php base image, with the SADP-Docker hardening in `server-opts.d/coolify.conf`: hidden PHP version, no Vite manifest, immutable build assets, Reverb `/app/` and terminal WebSockets through the panel port, and a 256 MB request body limit
