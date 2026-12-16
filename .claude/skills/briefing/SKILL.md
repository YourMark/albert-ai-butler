---
name: briefing
description: Session start for Albert Free. Reads AGENTS.md and the shared rules in full, then the repo's tooling, git state across the Albert plugins and the testing setup, reports what looks off, and waits for the task.
argument-hint: "[area to read deeper, eg. safe-mode or oauth]"
disable-model-invocation: true
---

Get up to speed on Albert Free before the task is given. Read files with the Read
tool and list folders with Glob. Don't change files, install, build, run tests or
quality tools. Run only the commands named below.

## 1. Project instructions

- `AGENTS.md` in full, even if a copy is already in context. Its "never" rules apply
  to all later work.
- Every rule in `agent-rules/` it links, in full, and `agent-rules/review.md`: the
  standard a change is reviewed against.
- `.claude/rules/patterns.md` in full. List `.claude/rules/` and note each area rule's
  `paths:`. The others load when their code is touched; read them now only for the
  focus area (step 6).

## 2. Tooling

- `composer.json`: the scripts.
- `phpunit-unit.xml.dist`, `phpunit.xml.dist` and `phpstan.neon`: the suites and the
  analysis level and paths.
- `.github/workflows/`: list them, and read the triggers and jobs of `tests.yml` and
  `code-quality.yml`.
- `.claude/settings.json`: the hooks and permission gates.

## 3. Git state

In this repo:
- `git status -sb`, `git log --oneline -10` and `git worktree list`.
- `git rev-list --left-right --count HEAD...origin/development`: how far the branch
  is from `development`.
- `git submodule status`, and whether `git config core.hooksPath` points at
  `agent-rules/githooks` (`setup.sh` has run).

For each sibling add-on (`../albert-premium-service`, `../albert-woocommerce`):
`git -C <path> status -sb`. An add-on on an old branch tests against a different Free
than this one.

## 4. Docs

- `README.md`: the headings, and the sections on development and architecture.
- `readme.txt`: the newest changelog entry, to see how entries are written.
- `.claude/skills/albert-hooks/SKILL.md`: the headings. It is the public API the
  add-ons build on.
- `docs/`: the headings of each file.

## 5. Testing

- `tests/bootstrap-unit.php`, `tests/bootstrap.php`, `tests/TestCase.php` and the
  headings of `tests/wp-function-stubs.php`: how unit and integration tests are set up.
- List `tests/Unit/` and `tests/Integration/` one level deep.

## 6. Focus area

If `$ARGUMENTS` names an area, read its `.claude/rules/<area>.md`, the folder under
`src/` it covers, and the tests for it.

## 7. Report

Reply in a few lines:
- The branch, its distance from `development`, and anything that looks off: uncommitted
  changes, a submodule pointer that differs from the checked-out commit, git hooks not
  installed, missing `vendor/`, an add-on on an unexpected branch.
- Anything in the docs that contradicts another doc or the code you looked at, eg. a
  rule linked from `AGENTS.md` that doesn't exist in `agent-rules/`.

Don't list what you read. Then say you're ready, and wait for the task.
