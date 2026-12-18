---
type: security
---
Checked the host access of the Docker Compose file that a deployment reads from its own checkout

- Since upstream v4.7.11 a deployment reads the Compose file from its checkout. Host paths, privileged mode, and other host access that a non-admin may not add now stop the deployment there too, also for pull request previews of the same repository
