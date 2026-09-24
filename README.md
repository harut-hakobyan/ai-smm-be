# AI SMM Backend

Multi-tenant Laravel API for the isolated AI SMM SaaS platform.

## Foundation

- Laravel 12 / PHP 8.4
- Laravel Sanctum SPA authentication
- Tenant/workspace isolation
- Business profiles (website optional)
- Tenant-level autopilot and publishing kill switches
- Encrypted social credential storage foundation
- MySQL, Redis, queue and scheduler containers
- Production deployment workflow for AWS Lightsail

The AI agents and Meta OAuth are intentionally added after the tenant boundary is proven.

Production API binds to `127.0.0.1:8091` behind host Nginx.

Health endpoints: `GET /up` and `GET /api/v1/health`.

> Backend deployment trigger: 2026-09-25
