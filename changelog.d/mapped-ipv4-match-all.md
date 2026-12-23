### Security

- **IP allowlist.** An IPv4-mapped entry with prefix `/96` (`::ffff:0:0/96`) no longer matches every IPv4 client. It is now an invalid entry, like shorter mapped prefixes.

### Upgrade notes

- An allowlist that holds an IPv4-mapped `/96` entry now refuses its key from every address. To allow all IPv4 addresses, write `0.0.0.0/0`. `IpAllowlistService::isValidEntry()` refuses the mapped form in new input.
