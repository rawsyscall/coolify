---
type: fixed
---
Preview deployments of pull requests that closed while the server was not functional, which stayed queued and deployed the closed pull request later ([#13038](https://github.com/coollabsio/coolify/issues/13038))

- The queued deployments of the pull request are cancelled at once, and the preview leaves the `Preview Deployments` list
- The containers and files of the preview are removed by the daily cleanup once the server is reachable again
- A preview that a user deletes while its server is down is cleaned up the same way
