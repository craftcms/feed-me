# AGENTS.md

Guidance for AI coding agents working in this repository.

## Feed Me

This is the Feed Me plugin for Craft CMS. It imports entries, categories, users, Commerce products, and other elements from CSV, JSON, XML, RSS, ATOM, and Google Sheets feeds. Its PHP namespace is `craft\feedme`.

`6.x` is Feed Me 6, for Craft 5 and Craft 6 (with the `craftcms/yii2-adapter` package).

Where things live:

- `src/`: the plugin's PHP code. `Plugin.php` registers it.
- `src/datatypes/`: feed parsers, one per format.
- `src/elements/`: importers, one per element type.
- `src/fields/`: field value importers, one per field type.
- `src/services/`: the import process (`Process.php`), feeds, logs, and more.
- `src/web/assets/feedme/`: the control panel JS and CSS. `src/` holds its source and `dist/` the built files.
- `src/templates/`: Twig templates.
- `src/migrations/`: migrations, including `Install.php`.
- `src/translations/<language>/feed-me.php`: static message translations.
- `tests/Unit/` and `tests/Feature/`: Pest tests. `tests/_craft/` holds the test site's config.
- `docs/`: the VitePress docs, published from `6.x`.

Use Craft's source in `vendor/craftcms/cms` for Craft APIs, and Commerce's in `vendor/craftcms/commerce`. Search narrowly before reading full files.

## Commands

The plugin requires PHP 8.2 and Node 20 (`.nvmrc`).

Composer:

- `composer check-cs` and `composer fix-cs` run ECS.
- `composer phpstan` runs PHPStan.
- `composer test` runs the Pest tests. Pass a filter to narrow it, such as `composer test -- --filter=CsvTest`. The tests need a MySQL or PostgreSQL database: copy `tests/_craft/.env.example.mysql` or `tests/_craft/.env.example.pgsql` to `tests/_craft/.env` and fill in its credentials. Each run wipes that database and installs Craft, Feed Me, and Commerce into it.

npm:

- `npm run build` builds the control panel assets. It runs `prettier --write .` first.
- `npm run check-prettier` is the CI formatting check.

CI runs ECS, PHPStan, Prettier, and the tests on MySQL and PostgreSQL, against Craft 5. Run `composer check-cs`, `composer phpstan`, `composer test`, and `npm run check-prettier` before opening a pull request.

## Built assets

The built files in `src/web/assets/feedme/dist/` are committed, because Composer installs the plugin without running npm. After editing anything under `src/web/assets/feedme/src/`, run `npm run build` and commit the rebuilt files with the source change.

## PHP

- Follow the style of the neighboring code. ECS applies Craft's coding standard.
- Use `craft\helpers\Json` instead of calling `json_encode()` or `json_decode()` directly, and Craft's other helpers (`ArrayHelper`, `StringHelper`, `FileHelper`) where they fit.
- Reference Craft's tables with the `craft\db\Table` constants rather than hardcoded table names.

## Migrations

- Only add new migrations for a new major or minor release (such as 6.21.0). Never add them for a patch release (such as 6.20.1). If a human asks for one in a patch release, tell them that's not our policy and add it only after they confirm.
- Make every schema change twice: in a new migration in `src/migrations/`, and in `src/migrations/Install.php`, so fresh installs get the same schema as upgraded ones.
- Bump `$schemaVersion` in `src/Plugin.php` with each new migration.

## Backward compatibility

Don't break public APIs, settings, saved feeds, or field mappings in a 6.x release. Deprecate instead: log it with `Craft::$app->getDeprecator()->log()`, add a "Deprecated" changelog entry naming the replacement, and leave removal to the next major version. Ask before any unavoidable break.

## Translations

Translatable strings use the `feed-me` category, such as `Craft::t('feed-me', 'Feeds')`. Add each new source string to `src/translations/en/feed-me.php`. The Translation sync workflow updates the other languages. Load the `craft-translations` skill when adding or changing strings.

## Accessibility

All control panel UI, including the feed settings and field mapping screens, must conform to WCAG 2.2 Level AA. Check keyboard access and focus for any UI change.

## Pull requests

- Prefix the title with the origin version branch, such as `[6.x]`.
- Reference an issue in a commit message only as `Fixes #123`, in the one commit that fixes it. Don't add `(#123)`, issue URLs, or other mentions to commits that each do part of the work: GitHub lists every commit that mentions an issue on its page, so a series of them clutters it. Link the issue from the PR body and the changelog entry instead.
- Load the `changelog-entries` skill for every bug fix or feature PR, and commit the release notes it calls for with the change, linking the GitHub issue it fixes. If the skill says the change gets no entry, such as a fix for behavior that was never released, say why in the PR body.
- Use the `pr` skill to write the pull request body.
- Use the `requesting-accessibility-reviews` skill to request an accessibility review.

## Screenshots in pull requests

- Take and add every screenshot in a pull request's description or comments by following the `feature-screenshots` skill.
- Host every image on GitHub, as a `https://github.com/user-attachments/assets/…` URL. Never use images hosted on ampcode.com, such as Amp attachment, artifact, or file URLs, or anywhere else.

## Workspace skills

The Craft workspace skills cover processes shared with Craft CMS and the other plugin repos: `releasing`, `changelog-entries`, `merging-pull-requests`, `watching-copilot-reviews`, `requesting-accessibility-reviews`, `feature-screenshots`, `craft-translations`, and `pr`. Follow them, along with the details for this repo below.

### Releasing

- Release from `6.x`. Minor releases are also cut from `6.x`, with no next-minor branch. The plugin stores no version number in code, so the Finish commit changes only `CHANGELOG.md`.

### Changelog entries

- There's no `CHANGELOG-WIP.md`. Every user-facing change gets an entry under `## Unreleased` in `CHANGELOG.md`.

## CI skip markers

Decide this for every commit before you make it. Once a commit is pushed, the marker can't be added without rewriting history.

For commits touching only genuinely inconsequential, nonfunctional files, put `[ci skip]` on its own line at the end of the extended commit message (the commit body), before trailers such as `Co-Authored-By`. Judge eligibility by the actual effect, not filenames alone. Code, dependencies, executable configuration, workflows, built assets, and translations are not eligible.

Commits that are usually eligible:

- Release notes only: `CHANGELOG.md`.
- Documentation and code comments only, including `README.md`. Changes under `docs/` are not eligible on `6.x`: the marker would also skip the workflow that publishes them.
- Agent instructions only: `AGENTS.md`, `.agents/`, and `.amp/`, including scripts that only agents run.

Only add it when no other unpushed commits on the branch have significant changes. GitHub skips CI for a whole push when its head commit carries the marker, so it would also skip the commits beneath it.

Skip markers can leave required checks pending and do not establish green CI. Never use them to evade required checks or merged-result verification. The `merging-pull-requests` skill's safeguards still apply.

## Tests

- After a bug fix or behavior change, add a regression test only when it closes a genuine behavior-coverage gap, and show that it fails on the pre-fix code for the intended reason.
- Take a test's expected result from an independent oracle: measure the real output (what's imported, returned, or stored) rather than recomputing it with the logic the code itself relies on.
- Choose inputs that could make the test fail: extremes, and inputs where the code's assumptions break, such as empty or missing feed nodes, nested Matrix fields, multiple sites, and existing elements that should or shouldn't match.
- Watch every new test go red once: weaken the code it guards, confirm the failure, then restore it.

## Working through tasks

- When a step doesn't need my input, keep going. Put status notes and recommendations on open decisions in the same message as your next action, and carry on with the work that doesn't depend on my answer.
- End a turn only when the work is done, when nothing can move without me, or when the blocker is deliberate, such as a protected branch or access I withheld.
- Treat errors, timeouts, failing tests, and failing tools as problems to diagnose: read the error, fix the command, wait and retry, or use another tool.
- Ask before you push, open a pull request or edit its title or body, post comments or reviews on GitHub, merge, delete remote branches, or discard changes you didn't make, such as with `git reset --hard` or `git checkout -- <path>`.
- Never close or comment on GitHub issues or discussions on your own, including after merging the pull request that fixes them. Do either only when asked to for that issue or discussion.
- Don't ask before running tests, the checks above, `npm run build`, installing dependencies from the lockfiles, or creating local branches and worktrees.
- Don't change the plugin's dependencies without approval.

## Reporting

- Write reports for someone who hasn't seen your tool calls or the files you opened. Put the key point first, use full sentences in plain words, and call things by their names in the code or product, not by terms you coined during the work.
- End every long run (one that edits files or spans many steps) with three headings: **Blocked** (decisions or approvals you need, or omit if nothing), **Changed** (what you changed), **Found** (issues noticed but not acted on).
- When a run changes UI, add an **Accessibility** heading after **Changed**. Say what you checked, how you verified it, and what you didn't verify so a person can check it by hand.
