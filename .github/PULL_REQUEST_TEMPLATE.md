## Summary

- What does this pull request change and why?

## Affected Components

- [ ] Rust Engine (`engine/`)
- [ ] Laravel Web Panel (`hajibot/`)
- [ ] Frontend / Blade UI (`hajibot/resources/`)
- [ ] Docker / Deployment (`deploy/`)
- [ ] Documentation

## Verification Checklist

- [ ] `cd engine && cargo fmt --all -- --check && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace`
- [ ] `cd hajibot && ./vendor/bin/pint --test && ./vendor/bin/phpunit`
- [ ] `cd hajibot && npm run build`
- [ ] Multi-database portability checked (SQLite / MySQL / PostgreSQL)
- [ ] No secrets, tokens, or local `.env` values committed
