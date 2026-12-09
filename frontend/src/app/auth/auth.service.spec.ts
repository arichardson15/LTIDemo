import {
  provideHttpClient,
  withXsrfConfiguration,
} from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { firstValueFrom } from 'rxjs';
import { AuthService } from './auth.service';
import { AuthenticatedUser, LoginCredentials } from './auth.types';

const student: AuthenticatedUser = {
  id: 7,
  name: 'Student Example',
  email: 'student@example.com',
  role: 'student',
};

describe('AuthService', () => {
  let authService: AuthService;
  let httpTestingController: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(
          withXsrfConfiguration({
            cookieName: 'XSRF-TOKEN',
            headerName: 'X-XSRF-TOKEN',
          }),
        ),
        provideHttpClientTesting(),
      ],
    });

    authService = TestBed.inject(AuthService);
    httpTestingController = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpTestingController.verify();
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
  });

  it('initializes CSRF and logs in using a relative URL and XSRF header', async () => {
    document.cookie = 'XSRF-TOKEN=csrf-test-token; path=/';
    const credentials: LoginCredentials = {
      email: student.email,
      password: 'local-password',
    };

    const login = firstValueFrom(authService.login(credentials));
    const csrfRequest = httpTestingController.expectOne('/sanctum/csrf-cookie');
    expect(csrfRequest.request.method).toBe('GET');
    expect(csrfRequest.request.withCredentials).toBe(true);
    csrfRequest.flush(null);

    const loginRequest = httpTestingController.expectOne('/api/auth/login');
    expect(loginRequest.request.method).toBe('POST');
    expect(loginRequest.request.body).toEqual(credentials);
    expect(loginRequest.request.withCredentials).toBe(true);
    expect(loginRequest.request.headers.get('X-XSRF-TOKEN')).toBe('csrf-test-token');
    loginRequest.flush({ data: student });

    await expect(login).resolves.toEqual(student);
    expect(authService.currentUser()).toEqual(student);
    expect(authService.state()).toBe('authenticated');
  });

  it('restores the authenticated user after a new service instance loads', async () => {
    const restoration = firstValueFrom(authService.restore());
    const request = httpTestingController.expectOne('/api/user');

    expect(request.request.method).toBe('GET');
    expect(request.request.withCredentials).toBe(true);
    request.flush({ data: student });

    await expect(restoration).resolves.toEqual(student);
    expect(authService.currentUser()).toEqual(student);
    expect(authService.state()).toBe('authenticated');
  });

  it('clears authentication state when the session has expired', async () => {
    const restoration = firstValueFrom(authService.restore());
    const request = httpTestingController.expectOne('/api/user');
    request.flush(
      { message: 'Unauthenticated.' },
      { status: 401, statusText: 'Unauthorized' },
    );

    await expect(restoration).resolves.toBeNull();
    expect(authService.currentUser()).toBeNull();
    expect(authService.state()).toBe('unauthenticated');
  });

  it('clears the client state after the server logs the user out', async () => {
    authService.currentUser.set(student);
    authService.state.set('authenticated');

    const logout = firstValueFrom(authService.logout());
    httpTestingController.expectOne('/sanctum/csrf-cookie').flush(null);
    const request = httpTestingController.expectOne('/api/auth/logout');

    expect(request.request.method).toBe('POST');
    expect(request.request.withCredentials).toBe(true);
    request.flush(null);

    await expect(logout).resolves.toBeUndefined();
    expect(authService.currentUser()).toBeNull();
    expect(authService.state()).toBe('unauthenticated');
  });
});
