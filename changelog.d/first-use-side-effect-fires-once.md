### Fixed

- **First use.** `UsageSideEffectContract::afterRecorded()` receives `wasFirstUse = true` once per key. Concurrent first requests on a new key all received it before.
