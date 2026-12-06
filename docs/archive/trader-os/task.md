Trader OS – Morning Brief Visual Fidelity Sprint
Objective

The current implementation is architecturally correct but visually incorrect.

This sprint is NOT about features.

This sprint is NOT about business logic.

This sprint is NOT about Morning Brief content.

This sprint is 100% about reproducing the visual design of morningbrief.png.

Treat morningbrief.png as the product specification.

The Problem

The current page still looks like a documentation page.

The reference is an institutional trading terminal.

Although the content is mostly correct, the presentation is completely different.

Do NOT redesign.

Do NOT simplify.

Do NOT use your own judgement.

Replicate the reference.

CRITICAL

You are not designing.

You are reverse engineering.

Every pixel should move closer to morningbrief.png.

If you think something can be improved,
ignore that thought.

If something looks unusual in the reference,
copy it anyway.

Current Problems

The current implementation still has these issues:

❌ Looks like a document

❌ Large empty whitespace

❌ Cards are too large

❌ Information density is very low

❌ Only two market cards

❌ Opportunity Board looks like a list instead of dashboard widgets

❌ Layout is vertically stacked

❌ Typography hierarchy does not match

❌ Grid does not match

❌ Overall page does not resemble the reference

Your Goal

When someone opens TradeGenome,

their first reaction should be

"This looks like the Morning Brief reference."

Not

"This is another implementation."

Mandatory Rules
DO NOT TOUCH
Morning Brief engine
DTOs
Services
Domain logic
ViewModels
Alpine behaviour
Existing data
Copy
Explain sections

Only change the presentation layer.

Layout

The layout should follow the reference exactly.

Header

Same proportions.

Same spacing.

Same alignment.

Same density.

Left Sidebar

Recreate the left navigation from the reference.

Each numbered section should occupy approximately the same height.

Spacing should closely match.

Typography should closely match.

Top Market Strip

The current implementation shows only two large cards.

The reference shows a compact row of multiple market cards.

Recreate that layout.

Cards should have the same width ratio as the reference.

Dashboard Grid

This is the biggest issue.

The current implementation is a vertical document.

The reference is a dashboard.

Convert everything into a dashboard grid.

Use CSS Grid.

Not Flexbox columns.

Cards

Every visible block should become a dashboard card.

Cards should have:

identical radius
identical padding
identical spacing
identical borders
identical shadows
identical header treatment
Typography

Reduce excessive font sizes.

Increase information density.

The reference displays much more information without feeling crowded.

Match that.

Vertical Rhythm

Reduce unnecessary whitespace.

Cards should sit much closer together.

The page should fill the viewport.

Information Density

The current page wastes large areas.

The reference uses almost every pixel.

Target the same density.

Width

Use the full browser width.

The content should span almost the entire available area.

Avoid article-style layouts.

Grid Alignment

All cards must align on a strict grid.

No random heights.

No random spacing.

Visual Fidelity

When implementing,

constantly compare against morningbrief.png.

Do not compare against your previous implementation.

The reference is the source of truth.

Expected Workflow
Open the reference image.
Compare current implementation.
List every visible difference.
Fix only those differences.
Repeat.

Do NOT stop after one pass.

Continue until the differences become negligible.

Definition of Done

The page should satisfy all of these:

Same overall composition as the reference.
Same dashboard feel.
Same information density.
Same spacing rhythm.
Same visual hierarchy.
Same card system.
Same grid alignment.
Same proportions.

The content may differ because the Morning Brief engine is different.

The presentation should not.

Final Review

Before declaring completion:

Create a checklist comparing your implementation against morningbrief.png.

List every remaining visual difference.

If more than five noticeable differences remain,

do not consider the task complete.

Continue refining until the page visually matches the reference as closely as practical.