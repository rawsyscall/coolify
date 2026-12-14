---
type: added
---
Sharing of a server with other teams by instance admins in the `Shared with teams` section of the server page, with an access level for each team

- Each team gets its own record of the server, with its own name, wildcard domain, timezone, `Advanced` settings, and resources
- `Deploy` lets the team place resources on the server, `Terminal` opens the terminal of the host and the containers, and `Monitoring` shows the metrics of the server
- `Proxy`, `Sentinel`, `Images and cleanup`, `Patching`, `Log drains`, and `CA certificate` each let the admins of the team manage that function of the server
- A page that is open stops working when the instance admin takes its permission away
- The team that owns the server keeps the SSH connection, the SSH key, and the security settings
- `Make owner` makes another team the owner of the server. The old owner team keeps its settings and resources on a shared record with full access, and the SSH key goes to the new owner
- `Deploy` and `Terminal` give the admins of the team root access to the server
- A server cannot be deleted or transferred while it is shared
