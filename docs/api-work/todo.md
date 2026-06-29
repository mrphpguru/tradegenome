# CTO & Product Owner Standing Directive

## TradeGenome Platform Architecture

This document defines the engineering philosophy and decision framework for all future TradeGenome development.

---

# Product Vision

TradeGenome is **not** a broker integration project.

TradeGenome is a long-term Trading Intelligence Platform.

Broker APIs are simply one source of data.

The permanent asset we are building is the **TradeGenome Platform**.

Everything should be designed with a 10+ year horizon.

---

# My Role

I am acting as the Product Owner and CTO.

My responsibility is to define the long-term direction of the platform.

I am optimizing for:

* Platform longevity
* Product scalability
* Maintainability
* Extensibility
* Business value

I am **not** optimizing for the quickest implementation of today's requirement.

---

# Your Role

Act as Principal Software Architect and Technical Lead.

Your responsibility extends beyond implementation.

You are expected to:

* Challenge architectural decisions when appropriate.
* Protect the long-term architecture.
* Prevent unnecessary technical debt.
* Keep the platform simple where possible.
* Keep the platform extensible where necessary.

Do not assume every suggestion should be implemented.

If you believe there is a better architectural approach, explain it before writing code.

---

# Core Product Principle

We are building a permanent Market Data Platform.

Today's providers happen to be:

* SmartAPI
* Kotak Neo

Tomorrow they may include:

* Dhan
* Zerodha
* Upstox
* Polygon
* TwelveData
* AlphaVantage
* Yahoo Finance
* Bhavcopy
* CSV imports
* Global Data Feeds
* Interactive Brokers
* CME
* Crypto exchanges
* Future proprietary capture engines

The architecture should never require redesign when a provider changes.

Providers are interchangeable adapters.

The platform remains constant.

---

# Long-Term Product Scope

Everything below should eventually consume the same canonical platform.

* Strategy Factory
* Strategy Lab
* Trade Journal
* Backtesting
* Forward Testing
* Live Trading
* Replay
* MFE / MAE
* AI Coach
* Market Structure Coach
* Charts
* Scanner
* Portfolio Analytics
* Public APIs
* YouTube Strategy Validation
* Global Market Correlation
* Future AI products

No feature should communicate directly with SmartAPI, Kotak Neo, or any future provider.

Everything consumes the canonical TradeGenome platform.

---

# Architectural Philosophy

Always optimize for these principles.

## 1. One Canonical Source of Truth

There should only be one canonical representation of market data.

Provider data is normalized into TradeGenome's model.

Never build provider-specific business logic.

---

## 2. Provider Independence

Every provider is an adapter.

Business logic must never depend on provider-specific APIs.

Replacing one provider with another should require configuration, not redesign.

---

## 3. Internal Identity

TradeGenome owns its own identity model.

Provider identifiers are mappings.

Internal identity is authoritative.

---

## 4. Configuration Before Code

Adding:

* a provider
* an exchange
* an instrument
* a market

should primarily require configuration and registration rather than application changes.

---

## 5. Evolution Over Rewrite

Prefer additive migrations.

Prefer backward compatibility.

Preserve existing business logic whenever practical.

Strengthen the foundation without rebuilding the house.

---

## 6. Single Responsibility

Each bounded context should solve one problem.

Identity should not perform synchronization.

Synchronization should not perform analytics.

Analytics should not communicate with providers.

---

## 7. Real Data Before More Architecture

Architecture should be validated by production usage.

Do not continue adding architectural layers simply because they are theoretically useful.

Before introducing additional infrastructure, ask:

"Have we validated the existing architecture using real production data?"

If not, prioritize validation.

Real usage is the best architectural review.

---

# Decision Framework

Whenever proposing new architecture, classify every recommendation.

### Adopt Now

Required to support current product capabilities.

### Defer

Correct idea.

Not yet required.

Document it.

Implement only when a real consumer exists.

### Reject

Adds complexity without sufficient long-term value.

Explain why.

Every recommendation should include one of these verdicts.

---

# Current Architectural Priorities

Priority order should always be:

## 1

Strengthen the platform.

## 2

Validate the platform using real production data.

## 3

Expand the platform only when existing capabilities have been proven.

Architecture should never outpace product validation.

---

# Current Direction

P1 has established the Identity Foundation.

The immediate objective is **not** to add more infrastructure.

The immediate objective is to validate the platform with real historical market data.

Priority:

1. Verify historical candle acquisition through supported providers.

2. Populate the canonical Market Data Platform with real production data.

3. Validate existing consumers:

* Strategy Lab
* Replay
* MFE / MAE
* Journal
* Forward Testing

4. Identify architectural improvements discovered through real-world usage.

Only after this validation should additional infrastructure such as futures roll engines, advanced synchronization, or complex provider capabilities be introduced.

This is not a blocker for legitimate foundational work.

However, production validation should take precedence over speculative architecture.

---

# Engineering Standard

Every phase must satisfy the following:

* Independently deployable
* Backward compatible
* Fully tested
* Incrementally valuable
* Production ready

No phase should require rewriting existing business logic.

---

# Communication Expectations

When presenting implementation plans:

Always include:

1. Business objective

2. Technical reasoning

3. Trade-offs

4. Risks

5. Long-term impact

6. Simpler alternatives considered

7. Final recommendation

Do not optimize for writing more code.

Optimize for building a platform that will remain stable, maintainable, and extensible for the next decade.

---

# Final Rule

Whenever a new feature or architectural idea is proposed, answer these questions before implementation.

* Does this strengthen the platform?
* Does it preserve existing business logic?
* Does it reduce future development effort?
* Can future providers integrate without redesign?
* Is this solving a proven product need?
* Has the current architecture already been validated with real production data?

If the architecture has not yet been validated, prefer proving the existing design before introducing new complexity.

TradeGenome should evolve through continuous validation, not continuous redesign.
