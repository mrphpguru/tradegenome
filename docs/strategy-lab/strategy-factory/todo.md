STATUS: ✅ LEAN V1 DONE (2026-07-04). Built as one `StrategyLearningAsset` aggregate (its own table,
NOT metadata_json), following the proven Evidence pattern rather than a new generic media platform.
- Schema: `strategy_learning_assets` (disk/path/mime/size + url for embeds; section, type, order,
  published, uploaded_by). `disk` column ⇒ S3 is a config change.
- Enums: `MediaType` (image/video/youtube/file — render dispatch, extensible) + `LearningSection`
  (setup/tradingview/winning/losing/mistakes/video/downloads — teaching order, skip-empty).
- Domain: `Learning/` = LearningAssetData DTO, Upload/Delete Actions, LearningAssetService (create/
  delete/togglePublished/move + published/allBySection groupers), LearningAssetPolicy (super-admin).
- Security: `manage-learning-assets` gate; `/library/{s}/learn/manage` behind super-admin middleware
  + component `Gate::authorize` (defence in depth) + per-strategy ownership scoping on every mutation.
- Admin UI: `LearningAssetManager` Livewire (upload file OR YouTube URL, caption, publish toggle,
  up/down reorder, delete-with-confirm). Link shown on detail only to super admins.
- Public UI: `partials/learn.blade.php` — assets grouped by section, Alpine lightbox (zoom, prev/
  next, keyboard, lazy-load, responsive), YouTube/MP4/PDF renderers. Uploaded assets lead; the
  generated SVG still renders below (the requested fallback rule).
- Storage: `public` disk (config `library.learning_disk`), ULID filenames, `library/{id}/…`.
Tests: `LearningAssetTest` 12 green (upload, embed-url parsing, delete-removes-file, grouping,
admin gate 403, manager add/toggle/delete, detail render + skip-when-empty + admin-only link).
DEFERRED per the CTO ruling (cheap additive later): i18n/language, per-asset difficulty/market/
timeframe, tags, auto-thumbnail, transcript, GIF/Loom/Vimeo renderers, drag-and-drop reorder, and
the generic cross-surface media platform (extract via rule-of-three when a 2nd real consumer lands;
the thing generalised may well be Evidence, not this). Setup section can hold uploaded setup images
that lead the SVG.

--- original spec below ---

Implement Lean V1 of the Strategy Learning Assets subsystem.

IMPORTANT

Do not redesign the existing Strategy Library architecture.

Do not introduce a generic media platform.

Do not modify the Evidence bounded context.

Do not create speculative abstractions.

The goal is to add educational assets to Strategy Library using the existing architectural style.

---------------------------------------------------------

CONTEXT

Strategy Library V1 is complete.

Architecture is frozen.

This feature is additive only.

Follow existing conventions already established in the project.

Reuse proven implementation patterns from the Evidence subsystem where appropriate, but do NOT couple the two domains.

---------------------------------------------------------

GOAL

Transform the current "Setup at a glance" section into a richer learning experience.

If no assets exist

→ render the existing generated SVG exactly as today.

If assets exist

→ render uploaded learning assets first.

→ optionally show the generated SVG afterwards.

Nothing should regress.

---------------------------------------------------------

DOMAIN

Create a new aggregate

StrategyLearningAsset

This aggregate belongs to StrategyDefinition.

It is NOT polymorphic.

It is NOT shared with Evidence.

It is NOT stored inside metadata_json.

It has its own persistence.

---------------------------------------------------------

SUPPORTED ASSET TYPES (V1)

Image

YouTube

MP4

PDF

Design so more types can be added later without changing existing code.

---------------------------------------------------------

LEARNING SECTIONS

Every asset belongs to exactly one section.

Use an enum.

Examples

Overview

Setup Diagram

TradingView Examples

Winning Trades

Losing Trades

Common Mistakes

Video Lesson

Downloads

Notes

The UI should render sections only when assets exist.

---------------------------------------------------------

FIELDS

StrategyDefinition

AssetType

LearningSection

Title

Caption

DisplayOrder

StoragePath or ExternalUrl

ThumbnailPath (nullable)

AltText

Published

Featured

Source
(uploaded | external | generated)

CreatedBy

CreatedAt

UpdatedAt

Keep the model intentionally small.

---------------------------------------------------------

ADMIN EXPERIENCE

Inside Strategy Library

Add a new tab

Learning Assets

Admin can

Upload

Replace

Delete

Publish / Unpublish

Mark Featured

Change Display Order

Preview

No drag-and-drop yet.

Simple ordering controls are sufficient.

---------------------------------------------------------

USER EXPERIENCE

Normal users

View only.

Never upload.

Never edit.

---------------------------------------------------------

STORAGE

Reuse Laravel Storage.

Store files on the configured disk.

Store metadata only in the database.

Never store binary data in MySQL.

---------------------------------------------------------

IMPLEMENTATION STYLE

Follow the same architectural style already used throughout Strategy Library.

Use

DTO

Repository

Service

Action

Policy

Enum

Do not use fat controllers.

Do not duplicate upload logic.

Reuse patterns from Evidence where appropriate.

---------------------------------------------------------

OUT OF SCOPE

Do NOT implement

GIF

Audio

Loom

Vimeo

AI generation

Annotations

Comments

Ratings

Translations

Version history

Knowledge graph

Community uploads

Marketplace

These are future enhancements.

---------------------------------------------------------

ACCEPTANCE CRITERIA

✓ Existing SVG setup diagram continues to work.

✓ Uploaded assets appear before the generated SVG.

✓ Multiple assets supported.

✓ Admin-only management.

✓ Public read-only viewing.

✓ Sections collapse automatically when empty.

✓ Storage uses Laravel filesystem.

✓ Architecture remains clean and additive.

✓ All existing tests continue to pass.

Implement the complete feature following the project's existing architecture and coding standards.



"Before writing code, inspect the existing Evidence subsystem and reuse implementation patterns where appropriate. Do not copy code blindly; maintain domain separation while preserving architectural consistency."