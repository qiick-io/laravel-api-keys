### Fixed

- **`api-keys:check` and the default cache store.** When the quotas have their own store, the check no longer fails
  because `CACHE_STORE` is `null`, and it prints a warning when the default store cannot be built, for example
  `dynamodb` without the AWS SDK.
