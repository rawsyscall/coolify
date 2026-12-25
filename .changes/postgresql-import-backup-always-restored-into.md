---
type: fixed
---
PostgreSQL `Import backup` always restored into the default database when `Backup contains one database` was selected ([#13048](https://github.com/coollabsio/coolify/issues/13048))

- `Target database` takes the name of an existing database on the server; the API and MCP take `postgresql_database`
- Empty keeps the default database (`POSTGRES_DB`)
