import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of, throwError } from 'rxjs';
import { AuthService } from './auth.service';
import { AuthenticatedUser } from './auth.types';
import { guestGuard, roleGuard } from './auth.guards';

@Component({
  standalone: true,
  template: '',
})
class TestPage {}

const administrator: AuthenticatedUser = {
  id: 1,
  name: 'Admin Example',
  email: 'admin@example.com',
  role: 'administrator',
};

const student: AuthenticatedUser = {
  id: 2,
  name: 'Student Example',
  email: 'student@example.com',
  role: 'student',
};

describe('authentication route guards', () => {
  let authService: { restore: ReturnType<typeof vi.fn> };

  beforeEach(async () => {
    authService = {
      restore: vi.fn(() => of(null)),
    };

    await TestBed.configureTestingModule({
      imports: [TestPage],
      providers: [
        provideRouter([
          {
            path: 'administrator',
            component: TestPage,
            canActivate: [roleGuard('administrator')],
          },
          {
            path: 'student',
            component: TestPage,
            canActivate: [roleGuard('student')],
          },
          { path: 'login', component: TestPage, canActivate: [guestGuard] },
          { path: 'forbidden', component: TestPage },
        ]),
        { provide: AuthService, useValue: authService },
      ],
    }).compileComponents();
  });

  it('redirects an unauthenticated visitor to login', async () => {
    authService.restore.mockReturnValue(of(null));
    const harness = await RouterTestingHarness.create();

    await harness.navigateByUrl('/administrator');

    expect(TestBed.inject(Router).url).toBe('/login?reason=authentication-required');
  });

  it('redirects an authenticated user with the wrong role to forbidden', async () => {
    authService.restore.mockReturnValue(of(student));
    const harness = await RouterTestingHarness.create();

    await harness.navigateByUrl('/administrator');

    expect(TestBed.inject(Router).url).toBe('/forbidden');
  });

  it('allows the matching role to access its dashboard', async () => {
    authService.restore.mockReturnValue(of(administrator));
    const harness = await RouterTestingHarness.create();

    await harness.navigateByUrl('/administrator');

    expect(TestBed.inject(Router).url).toBe('/administrator');
  });

  it('redirects an authenticated visitor away from the login page', async () => {
    authService.restore.mockReturnValue(of(administrator));
    const harness = await RouterTestingHarness.create();

    await harness.navigateByUrl('/login');

    expect(TestBed.inject(Router).url).toBe('/administrator');
  });

  it('avoids redirect loops when the session check is unavailable', async () => {
    authService.restore.mockReturnValue(throwError(() => new Error('Offline')));
    const harness = await RouterTestingHarness.create();

    await harness.navigateByUrl('/administrator');

    expect(TestBed.inject(Router).url).toBe('/login?reason=session-check-failed');
  });
});
