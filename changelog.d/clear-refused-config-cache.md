### Fixed

- **Recovery from a refused config cache.** `config:clear`, `config:cache`, `optimize:clear` and `optimize` run when the
  cached config holds a value that the installed version refuses. Every other command and request still fails at boot,
  and `config:cache` still refuses to store such a value.
