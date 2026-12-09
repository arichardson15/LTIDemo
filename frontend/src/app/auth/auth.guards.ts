import { CanActivateFn, Router } from '@angular/router';
import { inject } from '@angular/core';
import { catchError, map, of } from 'rxjs';
import { AuthService } from './auth.service';
import { UserRole, dashboardPathForRole } from './auth.types';

export const guestGuard: CanActivateFn = () => {
  const authService = inject(AuthService);
  const router = inject(Router);

  return authService.restore().pipe(
    map((user) =>
      user
        ? router.createUrlTree([dashboardPathForRole(user.role)])
        : true,
    ),
    catchError(() => of(true)),
  );
};

export function roleGuard(requiredRole: UserRole): CanActivateFn {
  return () => {
    const authService = inject(AuthService);
    const router = inject(Router);

    return authService.restore().pipe(
      map((user) => {
        if (!user) {
          return router.createUrlTree(['/login'], {
            queryParams: { reason: 'authentication-required' },
          });
        }

        return user.role === requiredRole
          ? true
          : router.createUrlTree(['/forbidden']);
      }),
      catchError(() =>
        of(
          router.createUrlTree(['/login'], {
            queryParams: { reason: 'session-check-failed' },
          }),
        ),
      ),
    );
  };
}
