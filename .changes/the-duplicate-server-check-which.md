---
type: changed
---
The duplicate server check, which now covers only the servers of the own team, so different teams can add a server with the same IP and SSH port

- Each of these teams manages the proxy, Sentinel, and Docker cleanup of the host through its own record. Share the server instead to let one team manage the host
