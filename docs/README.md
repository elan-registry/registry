# Documentation Structure

This directory contains organized documentation for the Lotus Elan Registry
project, structured for different audiences and use cases.

## Quick Navigation

- **👥 [Owner Guides](guides/index.php)** - End-user guides for car owners
- **💻 [Development Docs](development/)** - Technical documentation for developers

## Directory Organization

### `/guides/` - Owner Guides

**Audience:** End users, car owners, registry members
**Access:** Public (no authentication required)

- **[index.php](guides/index.php)** - Owner guides portal
- **[Privacy Policy](../app/owner/privacy.php)** - Privacy policy and data handling practices
- **[Transfer FAQ](guides/car-transfer-faq.php)** - Frequently asked questions about car ownership transfers

### `/reference/` - Technical Reference

**Audience:** Car owners, researchers
**Access:** Public

- **[index.php](reference/index.php)** - Reference documentation portal
- **[Chassis Validation](reference/chassis-validation.php)** - Chassis number formats and validation rules
- **[Paint Colors](reference/paint-colors.php)** - Factory paint color reference
- **[Technical Articles](reference/technical-articles.php)** - Technical documentation
- **[Bibliography](reference/bibliography.php)** - Books that the registry cites
- **[Workshop](reference/workshop.php)** - Workshop and parts resources

### `/stories/` - Car Stories

**Audience:** Car owners, enthusiasts
**Access:** Public

- **[car-stories.php](../docs/car-stories.php)** - Car stories portal

### `/development/` - Development Documentation

**Audience:** Developers, DevOps, AI assistants
**Access:** Public (version controlled)

#### 🚀 START HERE

New to the project? Four documents, in this order:

1. **[SYSTEM_OVERVIEW.md](development/SYSTEM_OVERVIEW.md)** — what the registry does, who can do what, and what is deliberately not built
2. **[Registry Installation Guide][install-wiki]** — get it running
3. **[CLAUDE.md](../CLAUDE.md)** — conventions, commands, development workflow
4. **[CODING_STANDARDS.md](development/CODING_STANDARDS.md)** — how to write code here

`CLAUDE.md` is the canonical entry point. This index and the wiki follow its
order.

#### 📚 CORE DOCUMENTATION

- **[Architecture Guide][arch-wiki]** - System architecture, database, and class patterns
- **[PAGE_LOADING_FLOW.md](development/PAGE_LOADING_FLOW.md)** - Page initialization and file loading sequence
- **[DATABASE.md](development/DATABASE.md)** - Complete database schema and table relationships
- **[UserSpice Integration Guide][us-wiki]** - UserSpice integration and custom functions
- **[CODING_STANDARDS.md](development/CODING_STANDARDS.md)** - Code quality requirements, project conventions, and static analysis (PHPStan, phpcs, ESLint)
- **[UI_STANDARDS.md](development/UI_STANDARDS.md)** - **Read before any UI change** — color tokens, card hierarchy, component patterns
- **[STRICT_TYPE_HANDLING.md](development/STRICT_TYPE_HANDLING.md)** - PHP strict type handling patterns
- **[UserSpice framework guidance](../users/ai/00_start_here.md.php)** - Read this before you build a custom solution.

#### 🔧 SPECIALIZED TOPICS

- **[DEPLOYMENT.md](development/DEPLOYMENT.md)** - Production deployment procedures, migration run orders,
  and the read-only maintenance script `29-Report-Email-Event-Rekey.php` (#2358)
- **[FIX_SCRIPTS.md](development/FIX_SCRIPTS.md)** - Fix script creation guidelines
- **[BACKUP_SYSTEM.md](development/BACKUP_SYSTEM.md)** - BackupManager class API and usage
- **[EMAIL_SYSTEM.md](development/EMAIL_SYSTEM.md)** - Brevo email plugin setup and configuration
- **[ERROR_HANDLING.md](development/ERROR_HANDLING.md)** - Error handling patterns, ApiResponse, ElanRegistryAPI
- **[CLASSES.md](development/CLASSES.md)** - Custom application class documentation
- **[CSS_AND_ASSETS.md](development/CSS_AND_ASSETS.md)** - CSS file structure and build process
- **[DATATABLES.md](development/DATATABLES.md)** - DataTables configuration and server-side processing
- **[CONTRIBUTING.md](../CONTRIBUTING.md)** - Local setup, tests and pull requests
- **[ENVIRONMENT.md](development/ENVIRONMENT.md)** - Environment setup and configuration
- **[LOG_CATEGORIES.md](development/LOG_CATEGORIES.md)** - Audit logging constants for `logger()` calls
- **[RELEASE_NOTES_TEMPLATE.md](development/RELEASE_NOTES_TEMPLATE.md)** - Template for creating release notes
- **[RELEASE_INSTRUCTIONS_TEMPLATE.md](development/RELEASE_INSTRUCTIONS_TEMPLATE.md)** - Deploy sheet rendered by `/finish-milestone`
- **[adr/](development/adr/)** - Architecture Decision Records — why developers made significant technical choices

### `/testing/` - Testing Documentation

**Audience:** QA engineers, technical leads
**Access:** Public (version controlled)

- **[TESTING.md](testing/TESTING.md)** - PHPUnit and Playwright test execution
- **[PLAYWRIGHT_E2E.md](testing/PLAYWRIGHT_E2E.md)** - Two-tier Playwright testing strategy

### `/releases/` - Release Documentation

**Audience:** Project managers, stakeholders, users
**Access:** Public

- Version-specific release notes and change logs

## Contributing to Documentation

### Guide Pages (`/guides/`)

The site serves guide content as static HTML. Each page stores the content in a
PHP heredoc. To update a guide, edit `$htmlContent` in the relevant PHP file.
You do not need to run a build step.

### File Organization

- User-facing guides → `docs/guides/`
- Development docs → `docs/development/` (Markdown)
- Testing docs → `docs/testing/` (Markdown)
- Reference pages → `docs/reference/`

### Access Control

- Public guides in `docs/guides/` — no authentication required
- Development docs in `docs/development/` and `docs/testing/` — public, version-controlled

## External Documentation

- `/usersc/plugins/*/README.md` — Individual plugin documentation
- Third-party docs in `/vendor/` and `/node_modules/`

[arch-wiki]: https://github.com/elan-registry/registry/wiki/Elan-Registry-Architecture-and-Database-Design
[us-wiki]: https://github.com/elan-registry/registry/wiki/Customization-and-Integration-Patterns
[install-wiki]: https://github.com/elan-registry/registry/wiki/Registry-Installation
