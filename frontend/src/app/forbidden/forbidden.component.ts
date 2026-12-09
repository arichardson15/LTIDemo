import { Component } from '@angular/core';
import { RouterLink } from '@angular/router';

@Component({
  selector: 'app-forbidden',
  imports: [RouterLink],
  template: `
    <main class="message-page">
      <section>
        <p class="eyebrow">403 · FORBIDDEN</p>
        <h1>This page is not available to your account.</h1>
        <p>Sign in with an account that has the required role.</p>
        <a routerLink="/">Return to your dashboard</a>
      </section>
    </main>
  `,
  styles: `
    .message-page {
      align-items: center;
      display: flex;
      justify-content: center;
      min-height: 100vh;
      padding: 2rem;
    }

    section {
      max-width: 36rem;
    }

    .eyebrow {
      color: #b91c1c;
      font-size: 0.75rem;
      font-weight: 700;
      letter-spacing: 0.12em;
    }

    h1 {
      color: #172554;
      font-size: clamp(2rem, 6vw, 3rem);
    }

    p,
    a {
      color: #475569;
    }
  `,
})
export class ForbiddenComponent {}
