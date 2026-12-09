import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { computed, inject, Injectable, signal } from '@angular/core';
import {
  catchError,
  concatMap,
  finalize,
  map,
  Observable,
  of,
  shareReplay,
  tap,
  throwError,
} from 'rxjs';
import {
  AuthenticatedUser,
  LoginCredentials,
  ResourceResponse,
} from './auth.types';

export type AuthenticationState =
  | 'unknown'
  | 'loading'
  | 'authenticated'
  | 'unauthenticated'
  | 'error';

@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly http = inject(HttpClient);
  private restoreRequest: Observable<AuthenticatedUser | null> | null = null;
  private csrfRequest: Observable<void> | null = null;

  readonly currentUser = signal<AuthenticatedUser | null>(null);
  readonly state = signal<AuthenticationState>('unknown');
  readonly isAuthenticated = computed(() => this.state() === 'authenticated');

  ensureCsrfCookie(): Observable<void> {
    if (this.csrfRequest) {
      return this.csrfRequest;
    }

    this.csrfRequest = this.http
      .get<void>('/sanctum/csrf-cookie', { withCredentials: true })
      .pipe(
        map(() => undefined),
        finalize(() => {
          this.csrfRequest = null;
        }),
        shareReplay({ bufferSize: 1, refCount: false }),
      );

    return this.csrfRequest;
  }

  login(credentials: LoginCredentials): Observable<AuthenticatedUser> {
    this.state.set('loading');

    return this.ensureCsrfCookie().pipe(
      concatMap(() =>
        this.http.post<ResourceResponse<AuthenticatedUser>>(
          '/api/auth/login',
          credentials,
          { withCredentials: true },
        ),
      ),
      map(({ data }) => {
        this.currentUser.set(data);
        this.state.set('authenticated');

        return data;
      }),
      catchError((error: unknown) => {
        this.currentUser.set(null);
        this.state.set(
          error instanceof HttpErrorResponse && error.status === 422
            ? 'unauthenticated'
            : 'error',
        );

        return throwError(() => error);
      }),
    );
  }

  restore(): Observable<AuthenticatedUser | null> {
    const currentUser = this.currentUser();
    if (this.state() === 'authenticated' && currentUser) {
      return of(currentUser);
    }

    if (this.state() === 'unauthenticated') {
      return of(null);
    }

    if (this.restoreRequest) {
      return this.restoreRequest;
    }

    this.state.set('loading');
    this.restoreRequest = this.http
      .get<ResourceResponse<AuthenticatedUser>>('/api/user', {
        withCredentials: true,
      })
      .pipe(
        map(({ data }) => {
          this.currentUser.set(data);
          this.state.set('authenticated');

          return data;
        }),
        catchError((error: unknown) => {
          if (error instanceof HttpErrorResponse && error.status === 401) {
            this.currentUser.set(null);
            this.state.set('unauthenticated');

            return of(null);
          }

          this.state.set('error');

          return throwError(() => error);
        }),
        finalize(() => {
          this.restoreRequest = null;
        }),
        shareReplay({ bufferSize: 1, refCount: false }),
      );

    return this.restoreRequest;
  }

  logout(): Observable<void> {
    return this.ensureCsrfCookie().pipe(
      concatMap(() =>
        this.http.post<void>(
          '/api/auth/logout',
          {},
          { withCredentials: true },
        ),
      ),
      map(() => undefined),
      tap(() => this.clearAuthentication()),
      catchError((error: unknown) => {
        if (error instanceof HttpErrorResponse && error.status === 401) {
          this.clearAuthentication();

          return of(undefined);
        }

        return throwError(() => error);
      }),
    );
  }

  private clearAuthentication(): void {
    this.currentUser.set(null);
    this.state.set('unauthenticated');
  }
}
