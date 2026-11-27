The product direction is now frozen.

We are moving from architecture documents to validating the real product experience.

This is NOT an artifact.

This is NOT a standalone HTML page.

This is NOT a UI redesign.

Build a REAL page inside TradeGenome.

--------------------------------------------------

Objective

Create the first version of the Trader Operating System page.

This will eventually become the primary trader workspace.

--------------------------------------------------

Technology

Follow the existing project stack.

- Laravel 13
- Blade
- Livewire (only if appropriate)
- Tailwind CSS v4
- Existing TradeGenome design tokens
- Existing application layout
- Existing reusable Blade components

Do NOT introduce Bootstrap.

Do NOT introduce new CSS frameworks.

Do NOT create custom UI libraries.

Reuse existing components wherever possible.

--------------------------------------------------

Layout

Keep the existing Admin shell (sidebar, top navigation, page container).

Only replace the page content.

The attached PNG is the North Star.

Do NOT redesign it.

Do NOT invent a different homepage.

Follow the visual hierarchy of the PNG.

--------------------------------------------------

Route

Create

/admin/trader-os

Add a temporary sidebar item

Trader Operating System (Preview)

This is a preview page only.

--------------------------------------------------

Scope

Implement ONLY

✓ Beat 1 — DAY (Frozen)

✓ Beat 2 — OPPORTUNITY BOARD (Frozen)

Everything else should be placeholders.

Beat 3

Coming soon

Beat 4

Coming soon

Beat 5

Coming soon

Do not invent their content.

--------------------------------------------------

Data

Use realistic hardcoded sample data.

No APIs.

No database.

No engine integration.

No services.

No repositories.

No background jobs.

No architecture work.

This is a product validation page only.

--------------------------------------------------

Interaction

Explain sections should expand/collapse.

Use Alpine.js only if needed.

Animations should be subtle.

The page should feel calm and premium.

--------------------------------------------------

Visual Goals

The trader should understand the page in under 30 seconds.

Typography should be the primary hierarchy.

Avoid visual noise.

Whitespace is preferred over borders.

Cards should not feel like widgets.

The experience should feel like one continuous conversation.

--------------------------------------------------

Important

Do NOT optimise implementation.

Do NOT build infrastructure.

Do NOT connect engines.

We are validating product experience only.

--------------------------------------------------

Definition of Done

✓ Route exists

✓ Sidebar item exists

✓ Beat 1 implemented

✓ Beat 2 implemented

✓ Beat 3–5 placeholders

✓ Tailwind CSS v4 only

✓ Existing layout reused

✓ Desktop-first

✓ Looks and feels close to the approved PNG

--------------------------------------------------

STOP AFTER THIS.

Do not continue implementing Beat 3.

Wait for product review before writing more code.