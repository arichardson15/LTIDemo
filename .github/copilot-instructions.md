# Copilot Instructions for LTIDemo

LTIDemo is a language proficiency assessment platform intended to demonstrate senior-level software engineering, system architecture, asynchronous processing, security, and automated testing.

## Planned technology stack

The planned stack includes PHP 8.4, Laravel 13, Angular 21, TypeScript, Node.js 22, MySQL 8.4, SQL Server 2022, C#/.NET, Docker, AWS, Terraform, GitHub Actions, and SonarQube. Treat these as planned technologies; do not initialize frameworks, add dependencies, or introduce infrastructure unless the task calls for it.

## Engineering standards

- Follow SOLID principles and use dependency injection where appropriate.
- Keep controllers thin. Put complex business logic in focused services.
- Use explicit braces for every conditional statement. Avoid single-line `if` statements and multiline ternary expressions.
- Use strict TypeScript types; avoid `any` and unsafe type assertions.
- Prevent N+1 queries and avoid unnecessary database calls. Use the data-access patterns and query tools appropriate to the existing code.
- Consider security, scalability, performance, and failure scenarios in design and implementation.
- Write meaningful unit and integration tests for behavior being added or changed.
- Prefer the simplest design that meets the requirements. Avoid unnecessary abstractions and overengineering.
- Explain significant architectural decisions and their tradeoffs.

## Working practices

- Before making significant changes, present an implementation plan and wait for approval.
- Never commit or push changes without explicit approval.
- Never provision paid cloud infrastructure without explicit approval.
- Follow existing repository conventions and validate changes with the narrowest relevant tests and checks.
