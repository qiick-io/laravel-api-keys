### Security

- Refuse API keys marked as exposed, including secrets still in rotation grace.
- Rotate exposed keys with zero grace so clearing the exposure marker leaves displaced secrets unusable.
