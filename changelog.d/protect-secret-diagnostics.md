### Security

- Keep issued and rotated secrets, key digests, and expiry-notice claim tokens out of package diagnostics and serialization. Read token fields and authenticated records through their existing properties. Serialized authentication results and test doubles omit the sensitive state and cannot be restored.
