<div align="center">
  <img src="https://capsule-render.vercel.app/api?type=rect&amp;color=0d1117&amp;height=130&amp;section=header&amp;text=PromptVault&amp;fontSize=56&amp;fontColor=e6edf3&amp;fontAlignY=42&amp;desc=System%20Prompt%20Manager&amp;descAlignY=68&amp;descSize=16&amp;animation=fadeIn" width="100%" alt="PromptVault banner — System Prompt Manager" />
  <h1>PromptVault</h1>
  <p>A single-page system prompt manager for curating system prompts, Agent Skills, and subagents in the browser.</p>
  <img src="https://readme-typing-svg.demolab.com?font=Fira+Code&amp;weight=600&amp;size=22&amp;pause=1000&amp;color=38BDF8&amp;center=true&amp;vCenter=true&amp;width=600&amp;lines=Manage+system+prompts%2C+skills%2C+and+subagents;Copy+ready-to-use+SKILL.md+and+subagent+files;Send+prompts+to+your+chosen+LLM+chat" alt="Typing tagline: manage system prompts, skills and subagents; copy SKILL.md and subagent files; send prompts to your chosen LLM chat" />
  <br>
  <img src="https://skillicons.dev/icons?i=html,react,js,materialui&amp;theme=light" alt="Technologies: HTML, React, JavaScript, Material UI" />
</div>

## Features

- **Three content types** — system prompts, Agent Skills, and subagents, stored together in one vault.
- **Views and filters** — browse All, Prompts, Skills, Subagent, Favorites, or categories (Coding, UI/UX, Writing, Marketing, System), with item counts per view.
- **Fast search** — filter by title, content, category, model, or tags; press `Cmd+K` / `Ctrl+K` to focus search.
- **Copy-ready Markdown** — copy plain prompt text, or export Skills as `SKILL.md` (with `name`, `description`, `license`, `compatibility`, and `disable-model-invocation` frontmatter) and subagents as `.md` files with pi-subagents frontmatter (`thinking`, `tools`, `defaultContext`, `acceptanceRole`, `async`, `model`).
- **Send to an LLM chat** — open a prompt in a configured destination such as ChatGPT, Claude, Perplexity, Brave, Duck.ai, or Google Search; long URLs fall back to copying the prompt to the clipboard.
- **Create, edit, favorite, and delete** items in the UI, with confirmation before deletion.
- **JSON import and export** — export all prompts, skills, and subagents as a version-3 backup; import the same format or the legacy prompt array format.
- **Responsive dark UI** — desktop sidebar and card grid, plus a mobile drawer and floating action button.

## Tech Stack

- React 18 and Material UI 5 loaded from unpkg
- Emotion for Material UI styling and Babel Standalone for in-browser JSX
- Inter, JetBrains Mono, and Material Icons Round via Google Fonts
- Plain HTML, CSS, and JavaScript with no build step

## Requirements

- A modern browser with JavaScript enabled
- Network access for the CDN scripts and Google Fonts
- An HTTP server to load `data.json` and the optional `LLM-url` file; opening `index.html` directly via `file://` may be blocked by browser CORS rules

## Usage

### Quick start

Serve the project directory with any static HTTP server, then open the shown address:

```bash
python3 -m http.server 8000
```

Open `http://localhost:8000/` in your browser. The app loads its content from `data.json` on start.

### Working with items

1. Pick a view or category in the sidebar, or search from the top bar.
2. Use **New Prompt**, **New Skill**, or **New Subagent** to add an item; the form adapts to the selected type.
3. Use a card's **Copy** button to copy prompts or formatted Markdown for Skills and subagents.
4. Use **Export JSON** to download your current items and **Import JSON** to restore a backup. Changes made in the UI are kept in memory until exported; only the selected LLM destination is saved to browser storage.

### LLM destinations

The **Send** button on prompt cards opens the selected destination in a new tab. Destinations are read from `LLM-url` when available; built-in defaults are used otherwise.

## Configuration

| File or key | Purpose |
| --- | --- |
| `data.json` | Main vault data loaded at startup. Format: `{ "version": 3, "prompts": [...], "skills": [...], "subagents": [...] }`; a legacy array of prompts is also accepted. |
| `data2.json` | Additional sample dataset in the version-3 format; not loaded by default. |
| `LLM-url` | Optional custom destination list. Each line uses `NAME: URL`, where the URL contains the `IL_TUO_PROMPT` placeholder; lines starting with `#` are ignored. |
| `promptvault.llmTarget` | Browser `localStorage` key that remembers the selected default destination. |

To use a custom destination, edit `LLM-url` and reload the page. For example:

```text
CHATGPT: https://chatgpt.com/?q=IL_TUO_PROMPT
CLAUDE:  https://claude.ai/new?q=IL_TUO_PROMPT
```
