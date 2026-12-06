# 2026-12-01: Stored key digests carry their algorithm and format version

Store the algorithm and format version in every new digest. Readers can
verify older values while new writers adopt a different format.

| Item | Decision | Why |
| --- | --- | --- |
| Digest format | Both slots use `$algorithm$v=1$<lowercase hex>`. | The row's `hash_algorithm` and `token_version` describe its current credential. Each slot's tag keeps a mixed-format grace window verifiable. |
| Legacy values | A bare 64-character lowercase hex digest verifies as SHA-256. Rotation adds the tag when moving it into the grace slot. | Keys issued before the tag and imported digests keep working without a backfill. |
| Unknown values | Any other stored value (an unknown algorithm or version tag, uppercase hex, another encoding) never verifies, after a dummy compare. | Fail closed: a reader never guesses at a format it does not know. |
| Dispatch | After the prefix lookup, `TokenCodecService::match()` verifies the current digest against its algorithm column and the grace digest against its own tag. | The grace digest keeps verifying until `previous_key_valid_until`. |
| Width | Both digest columns are `string(255)`, case-exact, and `hash_algorithm` is at least `string(64)`. | A tagged SHA-256 digest is 76 characters and a tagged SHA-512 digest is 140. The unique index on 255 `utf8mb4` characters uses up to 1,020 bytes. |
| Algorithm rollout (2026-12-06) | New algorithms and digest tags can be added in a minor release. SHA-256 stays the default, with SHA-384 and SHA-512 available for issuance. | All readers understand the new tag before writers use it. Products persist the returned algorithm and avoid a fixed validation list for stored values. |

## Rotating to a new format later

1. Release a reader that verifies the new tag beside the current ones (old
   readers fail closed on it, so roll readers out before writers).
2. Switch issuance and rotation to the new tag. Existing rows keep their old
   digest until their next rotation, when the tagged digest moves to
   `previous_key_hash` and verifies there until the grace window ends.
3. Once no row carries the old tag (`key_hash` and an unexpired
   `previous_key_hash`), a later major release can drop its verifier. Rows
   still holding it then fail closed and need a rotation.
