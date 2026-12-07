---
type: added
---
Project, environment, and resource moves between teams by instance admins in the `Move to another team` section, without moving running containers

- The servers of the moved resources are shared with the target team, and admins of that team get root access to them
- Deploy keys, backup storages, tags, and referenced shared variables are copied to the target team. A Git source moves only when no other application of the old team uses it
- Managed DNS records and secret manager connections stay in the old team and must be set up again in the target team
