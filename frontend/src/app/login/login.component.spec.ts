import {
  provideHttpClient,
  withXsrfConfiguration,
} from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { LoginComponent } from './login.component';
import { DashboardComponent } from '../dashboard/dashboard';
import { AuthenticatedUser } from '../auth/auth.types';

const student: AuthenticatedUser = {
  id: 7,
  name: 'Student Example',
  email: 'student@example.com',
  role: 'student',
};

describe('LoginComponent', () => {
  let httpTestingController: HttpTestingController;
  let fixture: ComponentFixture<LoginComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [LoginComponent, DashboardComponent],
      providers: [
        provideHttpClient(
          withXsrfConfiguration({
            cookieName: 'XSRF-TOKEN',
            headerName: 'X-XSRF-TOKEN',
          }),
        ),
        provideHttpClientTesting(),
        provideRouter([
          { path: 'login', component: LoginComponent },
          { path: 'student', component: DashboardComponent },
        ]),
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(LoginComponent);
    httpTestingController = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => {
    httpTestingController.verify();
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
  });

  it('shows loading and navigates to the role dashboard after successful login', async () => {
    fixture.componentInstance.form.setValue({
      email: student.email,
      password: 'local-password',
    });
    fixture.componentInstance.submit();
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('Signing in securely…');

    httpTestingController.expectOne('/sanctum/csrf-cookie').flush(null);
    httpTestingController.expectOne('/api/auth/login').flush({ data: student });
    await fixture.whenStable();

    expect(TestBed.inject(Router).url).toBe('/student');
  });

  it('shows a generic invalid-credentials message after login failure', () => {
    fixture.componentInstance.form.setValue({
      email: student.email,
      password: 'wrong-password',
    });
    fixture.componentInstance.submit();

    httpTestingController.expectOne('/sanctum/csrf-cookie').flush(null);
    httpTestingController.expectOne('/api/auth/login').flush(
      {
        message: 'The given data was invalid.',
        errors: { email: ['These credentials do not match our records.'] },
      },
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(
      'Email or password is incorrect.',
    );
  });

  it('shows a rate-limit message when sign-in attempts are throttled', () => {
    fixture.componentInstance.form.setValue({
      email: student.email,
      password: 'local-password',
    });
    fixture.componentInstance.submit();

    httpTestingController.expectOne('/sanctum/csrf-cookie').flush(null);
    httpTestingController.expectOne('/api/auth/login').flush(
      { message: 'Too many attempts.' },
      { status: 429, statusText: 'Too Many Requests' },
    );
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(
      'Too many sign-in attempts.',
    );
  });
});
