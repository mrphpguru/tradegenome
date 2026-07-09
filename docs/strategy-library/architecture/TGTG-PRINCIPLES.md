# TradeGenome Architecture Principles
**Document ID:** TG-PRINCIPLES
**Version:** 1.0.0
**Status:** Draft
**Owner:** Product Architecture
**Last Updated:** 2026-07-01

---

# 1. Purpose

This document defines the fundamental architectural principles that govern every subsystem within TradeGenome.

These principles are technology independent and apply regardless of programming language, framework, database, infrastructure, or deployment model.

Every architecture document, implementation, and future subsystem MUST conform to these principles.

---

# 2. Vision

TradeGenome is not simply a trading platform.

It is a knowledge platform that enables traders to discover, validate, improve, execute, and continuously evolve trading methodologies using transparent evidence and reproducible research.

---

# 3. Core Philosophy

TradeGenome is built on five pillars.

• Research

• Evidence

• Experimentation

• Execution

• Continuous Improvement

Every feature within TradeGenome must strengthen one or more of these pillars.

---

# 4. Architecture Principles

## TG-001 — Product Before Technology

Technology serves the product.

The architecture must never be constrained by framework limitations.

Business rules always take precedence over technical implementation.

---

## TG-002 — Domain First

TradeGenome is designed around business domains.

Examples include:

- Strategy Library
- Strategy Lab
- Trading Journal
- Analytics
- Market Structure
- Opportunity Engine

Each domain owns its own responsibilities.

---

## TG-003 — Single Source of Truth

Every business concept has exactly one owner.

Examples

Published Strategy

→ Strategy Library

User Strategy

→ Strategy Lab

Journal

→ Journal Domain

Analytics

→ Analytics Domain

Ownership must never overlap.

---

## TG-004 — Separation of Concerns

Research

Experimentation

Execution

Analytics

AI

Reporting

must remain independent.

Each subsystem should have a single responsibility.

---

## TG-005 — Immutable History

Historical records must never be modified.

Corrections produce new versions.

History is append-only whenever possible.

---

## TG-006 — Version Everything

Every important artifact must support versioning.

Examples

Strategies

Research

Rules

Reports

Schemas

AI Prompts

Documentation

Version history is part of the product.

---

## TG-007 — Clone Before Modify

Published knowledge is immutable.

Users experiment on copies.

The canonical version always remains unchanged.

---

## TG-008 — Evidence Over Claims

TradeGenome never presents unsupported conclusions.

Every metric must have supporting evidence.

Every statistic must be reproducible.

Marketing language must never replace measurable facts.

---

## TG-009 — Derive Whenever Possible

Store facts.

Derive calculations.

Avoid duplicated derived data.

Example

Store trades.

Calculate Win Rate.

Do not manually maintain Win Rate.

---

## TG-010 — Explainability

Every important value shown to a user should answer:

Where did this come from?

Every calculation should be traceable.

---

## TG-011 — Reproducibility

Running the same inputs through the same engine should always produce identical outputs.

Research must be reproducible.

Verification must be reproducible.

Analytics must be reproducible.

---

## TG-012 — Transparency

TradeGenome should never hide assumptions.

Users should always understand:

- Data source
- Calculation method
- Version
- Evidence

---

## TG-013 — AI Assists, Never Fabricates

Artificial Intelligence may

- Explain
- Summarize
- Analyze
- Compare
- Suggest

Artificial Intelligence must never

- Invent performance
- Fabricate trades
- Modify historical evidence
- Guarantee profitability

---

## TG-014 — Build Once, Reuse Everywhere

Business logic belongs in reusable domain services.

Duplicate implementations are architectural defects.

---

## TG-015 — Read Models Are Disposable

Reports

Dashboards

Charts

Insights

Analytics

are derived views.

The system of record remains the domain model.

---

## TG-016 — Documentation Is Architecture

Documentation is part of the product.

Architecture documentation must evolve with the platform.

Implementation must follow architecture.

---

## TG-017 — Simplicity Before Complexity

Prefer the simplest architecture capable of supporting future growth.

Avoid premature optimization.

Avoid unnecessary abstraction.

---

## TG-018 — Backward Compatibility

Published research should remain accessible.

Version upgrades should not silently change historical meaning.

---

## TG-019 — Security By Design

Security is a design requirement.

Not a later enhancement.

Every subsystem should minimize permissions and expose only what is necessary.

---

## TG-020 — Performance Matters

Architecture should scale through good design.

Avoid unnecessary computation.

Cache only derived views.

Never cache the source of truth.

---

# 5. Architecture Decision Records

Every major architectural decision must be documented.

ADR format

Decision

Context

Options Considered

Decision

Consequences

Reference

---

# 6. Review Checklist

Before approving any new subsystem, verify:

✓ Single Responsibility

✓ Domain Ownership

✓ Immutable History

✓ Version Support

✓ Evidence Based

✓ Explainable

✓ Reproducible

✓ Extensible

✓ Secure

✓ Documented

---

# 7. Anti-Patterns

The following are prohibited.

❌ Duplicate business logic

❌ Multiple sources of truth

❌ Hidden calculations

❌ Mutable historical records

❌ Hardcoded business rules

❌ Undocumented architecture decisions

❌ Framework-driven design

❌ Business logic inside presentation layer

❌ Unsupported performance claims

---

# 8. Relationship To Subsystems

Every subsystem inherits these principles.

Examples

Strategy Library

Strategy Lab

Trading Journal

Analytics

Opportunity Engine

Market Structure Coach

Future modules must reference this document rather than redefine architectural principles.

---

# 9. Revision History

| Version | Date | Summary |
|----------|------|---------|
| 1.0.0 | 2026-07-01 | Initial architecture principles established. |

---

# 10. Status

Current Status

Draft

Architecture Review Required

After approval this document becomes:

FROZEN

No principle should change without an Architecture Decision Record (ADR).

---