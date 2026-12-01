---
type: security
---
Updated the runtime dependencies of the `coolify` image for the 2026-11 advisories
  - `nginx` from `1.31.8` to `1.31.10` (CVE-2026-113425, CVE-2026-118899, CVE-2026-120967, CVE-2026-120993, CVE-2026-121810, CVE-2026-123007, CVE-2026-123633, CVE-2026-123634, CVE-2026-123640, CVE-2026-125283, CVE-2026-132779)
  - `serversideup/php` from `8.4.27-v5.0.5` to `8.4.28-v5.2.2`, `cloudflared` from `2026.10.7` to `2026.11.2` (checksums verified), `Node.js` to `24.22.3`
  - `Laravel` to `12.74.0` (GHSA-8h64-cpq2-9h2g, GHSA-c25c-x5r7-2v5m)
  - Traefik pins `v3.7.20`, `v3.8.0` and `v2.11.64` for new proxies (GHSA-3rh5-223h-cpwr, GHSA-x5pf-cqh3-2gv8, GHSA-p956-6gvv-mxqp, GHSA-cp28-5662-543f, GHSA-ccgh-9g52-6vwg, GHSA-xv5x-242w-7hf7, GHSA-rr42-h8r2-f28g, GHSA-42x2-976f-ph52, GHSA-9657-c2gv-wjpj)
  - The `init` image of image scans from `alpine:3.22.7` to `alpine:3.22.8` (openssh and apk-tools security fixes)
