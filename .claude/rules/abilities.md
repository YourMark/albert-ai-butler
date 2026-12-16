---
paths:
  - "src/Abilities/**"
  - "src/Abstracts/**"
  - "src/Core/AbilitiesManager.php"
  - "src/Core/Plugin.php"
  - "tests/**/Abilities/**"
---

# Abilities

Design an ability (scope, name, description, inputs, output, annotations, errors) by `agent-rules/abilities.md`. This file covers how it is built.

Every ability extends `Albert\Abstracts\BaseAbility` and is added in `Plugin::build_abilities()` (add-ons: the `albert/abilities/register` action). Copy a sibling, such as `Posts/ViewPost.php`, rather than starting blank.

- Always set `meta.annotations` with `Core\Annotations::read|create|update|delete|destructive|action()`. Safe mode always holds an ability without `destructive => false`.
- `destructive` means removes or overwrites data beyond recovery, or has a wide impact, as in MCP. It does not mean delete: `remove-post-block` and `update-user` are destructive, an ordinary post update (revisions) is not. `AnnotationPresenter::is_destructive()` is the one answer for the chips and the environment policy.
- When a call is useless with only its required target, the schema's `description` says "Send the id and at least one of ...". Do not tighten an existing ability's schema to refuse such a call: a released ability accepted it, so it stays a no-op whose result says nothing changed (`changed: false` or `updated: false`). A new ability may refuse it with `minProperties: 2`.
- `check_permission(): bool|WP_Error`, usually `$this->require_capability( '...' )`.
- `execute( array $args ): array|WP_Error`. Never call your ability's `execute()` directly; WordPress registers `guarded_execute()` as the callback, which fires the before and after hooks.
- List any top-level result key holding a credential in `$sensitive_output_keys`, so observers and logs see `[redacted]`.
- Abilities are built on `wp_abilities_api_init`, never on `init`, so a frontend request loads none of their files. Read them through `Plugin::get_abilities_manager()`, which initialises the Abilities API if it has not run.
- IDs are `albert/{verb}-{noun}`. Text domain `albert-ai-butler`.
