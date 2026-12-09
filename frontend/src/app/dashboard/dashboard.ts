import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { Router } from '@angular/router';
import { RouterLink } from '@angular/router';
import { finalize } from 'rxjs';
import { AuthService } from '../auth/auth.service';
import { UserRole } from '../auth/auth.types';
import { ApiService } from '../api.service';

type ConnectionState = 'loading' | 'connected' | 'error';

@Component({
  selector: 'app-dashboard',
  imports: [RouterLink],
  templateUrl: './dashboard.html',
  styleUrl: './dashboard.scss',
})
export class DashboardComponent implements OnInit {
  private readonly apiService = inject(ApiService);
  private readonly authService = inject(AuthService);
  private readonly router = inject(Router);

  readonly connectionState = signal<ConnectionState>('loading');
  readonly healthStatus = signal<string | null>(null);
  readonly currentUser = this.authService.currentUser;
  readonly logoutError = signal<string | null>(null);
  readonly isLoggingOut = signal(false);
  readonly roleTitle = computed(() => {
    const role = this.currentUser()?.role;

    if (!role) {
      return 'LTIDemo';
    }

    const titles: Record<UserRole, string> = {
      administrator: 'Administrator',
      evaluator: 'Evaluator',
      student: 'Student',
    };

    return titles[role];
  });

  ngOnInit(): void {
    this.apiService.getHealth().subscribe({
      next: (response) => {
        this.healthStatus.set(response.status);
        this.connectionState.set('connected');
      },
      error: () => {
        this.connectionState.set('error');
      },
    });
  }

  logout(): void {
    this.logoutError.set(null);
    this.isLoggingOut.set(true);
    this.authService
      .logout()
      .pipe(finalize(() => this.isLoggingOut.set(false)))
      .subscribe({
        next: () => {
          void this.router.navigateByUrl('/login');
        },
        error: () => {
          this.logoutError.set('Unable to sign out. Check your connection and try again.');
        },
      });
  }
}
