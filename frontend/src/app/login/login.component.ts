import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import {
  FormControl,
  FormGroup,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { finalize } from 'rxjs';
import { AuthService } from '../auth/auth.service';
import { dashboardPathForRole } from '../auth/auth.types';

@Component({
  selector: 'app-login',
  imports: [ReactiveFormsModule, RouterLink],
  templateUrl: './login.component.html',
  styleUrl: './login.component.scss',
})
export class LoginComponent {
  private readonly authService = inject(AuthService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);

  readonly isSubmitting = signal(false);
  readonly errorMessage = signal<string | null>(null);
  readonly sessionNotice = signal<string | null>(this.noticeForReason(
    this.route.snapshot.queryParamMap.get('reason'),
  ));
  readonly form = new FormGroup({
    email: new FormControl('', {
      nonNullable: true,
      validators: [Validators.required, Validators.email],
    }),
    password: new FormControl('', {
      nonNullable: true,
      validators: [Validators.required],
    }),
  });

  submit(): void {
    this.errorMessage.set(null);
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }

    this.isSubmitting.set(true);
    this.authService
      .login(this.form.getRawValue())
      .pipe(finalize(() => this.isSubmitting.set(false)))
      .subscribe({
        next: (user) => {
          void this.router.navigateByUrl(dashboardPathForRole(user.role));
        },
        error: (error: unknown) => {
          this.errorMessage.set(this.messageFor(error));
        },
      });
  }

  private messageFor(error: unknown): string {
    if (error instanceof HttpErrorResponse) {
      if (error.status === 422) {
        return 'Email or password is incorrect.';
      }

      if (error.status === 429) {
        return 'Too many sign-in attempts. Wait a moment and try again.';
      }

      if (error.status === 419) {
        return 'Your security token expired. Refresh the page and try again.';
      }
    }

    return 'Unable to sign in right now. Check your connection and try again.';
  }

  private noticeForReason(reason: string | null): string | null {
    if (reason === 'authentication-required') {
      return 'Sign in to access your dashboard. Your session may have expired.';
    }

    if (reason === 'session-check-failed') {
      return 'We could not verify your session. Sign in again when the service is available.';
    }

    return null;
  }
}
