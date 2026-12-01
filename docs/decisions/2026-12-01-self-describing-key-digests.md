# 2026-12-01: Stored key digests carry their algorithm and format version

Team Leader bot, 2026-12-01, under the maintainer's pre-RC rule: every stored
hash or encrypted secret carries its algorithm and format version, so a future
rotation or algorithm change needs no table migration and old values keep
verifying during the transition. From the pre-RC audit of stored hashes of
2026-12-01.

| Item | Decision | Why |
| --- | --- | --- |
| Digest format | `key_hash` and `previous_key_hash` are written as `$sha256$v=1$<64 lowercase hex>` (`TokenCodec::DIGEST_TAG`). | The row's `hash_algorithm` and `token_version` describe the current slot only, and rotation overwrites them while the old digest moves to `previous_key_hash`. A tag on each value lets the two slots carry different formats during a grace window. |
| Legacy values | A bare 64-character lowercase hex digest verifies as SHA-256. Nothing rewrites it: it is replaced at the key's next rotation. | Keys issued before the tag, and product imports of older formats, keep working without a backfill. |
| Unknown values | Any other stored value (an unknown algorithm or version tag, uppercase hex, another encoding) never verifies, after a dummy compare. | Fail closed: a reader never guesses at a format it does not know. |
| Dispatch | After the prefix lookup, `TokenCodec::match()` checks the row's `hash_algorithm` (still `sha256` only), then verifies each slot by its own stored format. | The grace digest keeps verifying in its original format until `previous_key_valid_until`; the old prefix lookup is unchanged. |
| Width | Both columns are `string(255)`, case-exact. | A tagged SHA-256 digest is 76 characters and a tagged SHA-512 one 140, so the next algorithm needs no migration. The unique index on 255 `utf8mb4` characters (1,020 bytes) stays within MySQL's 3,072-byte key limit. |
| Changing the algorithm | Unchanged from `2026-11-24-sha-256-only.md`: only in a major release, with a new tag, dual verification during the transition and a rehash at rotation. | The tag removes the schema change from that work, not the contract change. |

## Rotating to a new format later

1. Release a reader that verifies the new tag beside the current ones (old
   readers fail closed on it, so roll readers out before writers).
2. Switch issuance and rotation to the new tag. Existing rows keep their old
   digest until their next rotation, when it moves to `previous_key_hash`
   verbatim and verifies there until the grace window ends.
3. Once no row carries the old tag (`key_hash` and an unexpired
   `previous_key_hash`), a later major release can drop its verifier. Rows
   still holding it then fail closed and need a rotation.
