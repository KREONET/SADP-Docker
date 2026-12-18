---
type: security
---
Read the payload of the instance Forgejo webhook only from the signed body

- A form delivery could carry another payload in the query string while its signature still matched
