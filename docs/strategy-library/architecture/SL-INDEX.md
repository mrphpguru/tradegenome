# Strategy Library Architecture Index

**Document ID:** SL-INDEX
**Project:** TradeGenome
**Subsystem:** Strategy Library
**Version:** 1.0.0
**Status:** Draft
**Owner:** Product Architecture
**Last Updated:** 2026-07-01

---

# Executive Summary

This document is the master index for the Strategy Library architecture.

It defines:

- documentation structure
- reading order
- document ownership
- implementation phases
- dependencies
- architecture status

Every contributor must begin here before reading any Strategy Library document.

---

# Purpose

The Strategy Library is one of the core products within TradeGenome.

Its responsibility is to provide a curated, research-driven library of verified trading strategies that users can study, compare, and use as templates for experimentation.

The Strategy Library is **not** responsible for:

- strategy editing
- strategy optimization
- backtesting
- forward testing
- live deployment

Those responsibilities belong to other TradeGenome domains.

---

# Architecture Philosophy

The Strategy Library follows all principles defined in:

TG-PRINCIPLES.md

Additional Strategy Library decisions are defined by:

SL-ADR documents.

---

# Documentation Structure

The Strategy Library documentation is divided into five major sections.

```
Strategy Library

├── Foundation
├── Research
├── Discovery
├── Technical
└── Implementation
```

---

# Foundation Documents

## TG-PRINCIPLES.md

TradeGenome-wide architectural principles.

Status

Draft

---

## SL-INDEX.md

Master index.

Status

Draft

---

## SL-00_PRODUCT_ARCHITECTURE.md

Defines the Strategy Library product.

Contains

- vision
- goals
- scope
- product philosophy

---

## SL-01_DOMAIN_MODEL.md

Defines

- domain entities
- ownership
- lifecycle
- relationships
- invariants

---

## SL-ADR-000_PHILOSOPHY.md

Defines

The Strategy Library philosophy.

---

# Research Documents

## SL-02_EVIDENCE_AND_VERIFICATION.md

Defines

Evidence architecture.

Verification model.

Verification lifecycle.

Performance evidence.

Trust model.

---

## SL-03_CONTENT_STANDARD.md

Defines

Research quality standards.

Mandatory sections.

Writing rules.

Editorial standards.

---

## SL-04_STRATEGY_PAGE.md

Defines

Strategy report structure.

Evidence presentation.

Examples.

Research sections.

---

# Discovery Documents

## SL-05_TAXONOMY.md

Categories.

Tags.

Markets.

Indicators.

Sessions.

Risk.

Difficulty.

---

## SL-06_COLLECTIONS.md

Editorial collections.

Featured strategies.

Learning paths.

Curated lists.

---

## SL-07_DISCOVERY.md

Browse.

Search.

Filters.

Sorting.

Recommendations.

---

# Technical Documents

## SL-08_DATABASE.md

Database design.

Aggregates.

Relationships.

Indexes.

Versioning.

---

## SL-09_IMPLEMENTATION_GUIDE.md

Laravel implementation.

Services.

Repositories.

Policies.

Livewire.

Queues.

Testing.

---

# Architecture Decision Records

The following Architecture Decision Records govern Strategy Library.

SL-ADR-000

Strategy Library Philosophy

---

SL-ADR-001

Published Strategies Are Read Only

---

SL-ADR-002

Clone Before Edit

---

SL-ADR-003

Evidence Over Claims

---

SL-ADR-004

Verification Is Evidence Driven

---

SL-ADR-005

Performance Is Derived

---

# Reading Order

Architecture should always be read in this order.

```
TG-PRINCIPLES

↓

SL-INDEX

↓

SL-00

↓

SL-01

↓

ADR Documents

↓

SL-02

↓

SL-03

↓

SL-04

↓

SL-05

↓

SL-06

↓

SL-07

↓

SL-08

↓

SL-09
```

---

# Implementation Order

Architecture Freeze

↓

Database

↓

Domain

↓

Research

↓

Discovery

↓

UI

↓

Testing

↓

Release

---

# Dependency Graph

```
TG-PRINCIPLES
        │
        ▼
SL-00
        │
        ▼
SL-01
        │
        ▼
ADR
        │
        ▼
Evidence
        │
        ▼
Discovery
        │
        ▼
Database
        │
        ▼
Implementation
```

---

# Ownership

Product Owner

Owns

Business vision.

Roadmap.

Requirements.

---

Architecture

Owns

Design.

Boundaries.

Decision Records.

---

Engineering

Owns

Implementation.

Testing.

Deployment.

---

Research Team

Owns

Strategies.

Evidence.

Verification.

Editorial quality.

---

# Current Sprint

Sprint

Strategy Library Architecture

Objective

Produce implementation-ready architecture.

Coding

NOT ALLOWED

Architecture

Required

---

# Definition of Done

The sprint is complete when

✓ All architecture documents exist

✓ All ADRs approved

✓ Domain model frozen

✓ Database approved

✓ Implementation guide completed

✓ Architecture review passed

---

# Document Status

| Document | Status |
|------------|----------|
| TG-PRINCIPLES | Draft |
| SL-INDEX | Draft |
| SL-00 | Draft |
| SL-01 | Draft |
| SL-ADR-000 | Pending |
| SL-02 | Pending |
| SL-03 | Pending |
| SL-04 | Pending |
| SL-05 | Pending |
| SL-06 | Pending |
| SL-07 | Pending |
| SL-08 | Pending |
| SL-09 | Pending |

---

# Future Documents

The following are intentionally excluded from Version 1.

Community Marketplace

Creator Economy

AI Strategy Generation

Strategy Ratings

Paid Strategy Marketplace

Public APIs

These will be documented separately after Version 1 architecture is frozen.

---

# Revision History

| Version | Date | Description |
|-----------|------------|-----------------------------|
| 1.0.0 | 2026-07-01 | Initial Strategy Library architecture index |

---

# Status

Draft

This document becomes **Frozen** after architecture review.

No future Strategy Library document may contradict this index without an approved Architecture Decision Record (ADR).
