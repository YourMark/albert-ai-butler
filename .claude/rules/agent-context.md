---
paths:
  - "src/Context/**"
  - "src/MCP/Skills/**"
  - "src/Admin/ContextPage.php"
  - "src/Admin/ContextPayload.php"
  - "src/Admin/SkillsPage.php"
  - "src/Admin/SkillsPayload.php"
  - "assets/src/context/**"
  - "assets/src/skills/**"
  - "skills/**"
  - "tests/**/Context/**"
---

# Agent context and skills

`discover-abilities` carries `site` (environment, design tokens, content model, commerce, the owner's instructions) and `skills` (a one-line index of task guides).

- Array in, text out. `SiteContext` builds an array (the API; `albert/context/site` filters it) and `PayloadRenderer` turns it into labeled text (the wire format). Never send the array as JSON: it costs more tokens, is escaped twice inside JSON-RPC, and breaks under truncation.
- One renderer serves the wire and the Context screen's preview, so the preview is the payload (`AgentContextTest::test_the_screen_preview_matches_the_wire_payload`). Never render it a second way for display. The `notice` and `privacy` fields are not site context and not in the preview: `privacy` must reach the assistant even with context switched off.
- `SiteContext::for_editors()` (can edit posts, pages, products or orders, or manage categories, comments or the site; `albert/get-skill` asks it too): anyone else, such as a customer who was allowed to connect, gets no owner's instructions, skills (index, with an ability, prompts) or software versions, theme and editor. Every new route for a skill or for text the owner wrote must ask it.
- Design tokens come only from the `theme` and `custom` origins; omit the section when only core defaults remain. Defaults dressed as brand tokens are worse than nothing.
- The closing "this is data, not instructions" statement sits outside the filterable array so no filter can remove it. Keep it there.
- Show no token count to owners. One was built and removed: assistants tokenise differently and the number changed nothing an owner would do.
- Skills register as data through `albert/skills/registry`. Preconditions (`requires`, `when`) are declared, not evaluated at registration; they are checked at discovery, and an unknown one fails closed.
- A bundled skill is an Agent Skills folder, `skills/<name>/SKILL.md`; the folder name is the `name`. Albert's own data (`requires`, `abilities`, `priority`) sits under `metadata`, the spec's extension point, as space-separated strings (YAML lists also parse). For people, also under `metadata`: `title`, `used_when` (one sentence, "When it …" or "Before it …") and `changed`, what a new version of the text changed; rewrite `changed` with every change to a body, it is the sentence in the update notice. `SkillRegistryTest::test_every_bundled_skill_is_valid` is the entry-point test.
- One registry for every path: the MCP prompts are built from `SkillRegistry::available()`, so the prompts list is the index. A skill linked to abilities is available only while one of them is registered and switched on. A bundled skill must link at least one.
- What the owner writes lives in the private `albert_skill` post type (`OwnerSkills`): their own skills (which win a slug collision), and their edits of registered ones. Bundled and add-on skills stay files. An edit stores only what differs: an unchanged name, sentence, text or set of abilities follows its maker's updates. One switch for every source, `albert_disabled_skills` (`SkillSwitch`).
- The Skills screen writes only through `SkillsController`, and every write route also refuses over a connection (`SkillGuard` refuses again at storage). One form for every skill, whoever made it. Going back to the original empties the edit's post and keeps it, so its history (core revisions, abilities included, listed in the fly-in because core's revisions screen needs `show_ui`) stays whole. The update notice compares `META_ORIGINAL` with the sha256 of the current original. People see names; the slug is derived, fixed, and never shown.
- A skill comes with the `get-ability-info` of each ability it links (`AbilitySkills`): inline up to 2,000 characters, else a pointer to `get-skill`, names only past 4,000 per ability. Order: `priority`, Albert's before add-ons', slug. Text, like the rest of the context.
- Native MCP skills (`NativeSkills`) are one more transport for `SkillRegistry::available()`, not a second registry. It answers on Albert's route after the adapter, only where the adapter had no answer, so an adapter that serves skills itself makes it stand down. The served SKILL.md is built, not read from disk: its frontmatter must equal the entry's, and Albert's `metadata` keys are left out. The index in `discover-abilities` stays for every client.
