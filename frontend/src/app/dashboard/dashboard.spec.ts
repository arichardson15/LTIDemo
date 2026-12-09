import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { signal } from '@angular/core';
import { of } from 'rxjs';
import { DashboardComponent } from './dashboard';
import { AuthService } from '../auth/auth.service';
import { AuthenticatedUser } from '../auth/auth.types';

const student: AuthenticatedUser = {
  id: 7,
  name: 'Student Example',
  email: 'student@example.com',
  role: 'student',
};

describe('DashboardComponent', () => {
  let fixture: ComponentFixture<DashboardComponent>;
  let httpTestingController: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [DashboardComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        {
          provide: AuthService,
          useValue: {
            currentUser: signal(student),
            logout: () => of(undefined),
          },
        },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(DashboardComponent);
    httpTestingController = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => {
    httpTestingController.verify();
  });

  it('shows a loading state while the health request is pending', () => {
    const request = httpTestingController.expectOne('/api/health');

    expect(fixture.nativeElement.textContent).toContain('Checking the Laravel API...');
    expect(request.request.method).toBe('GET');

    request.flush({ status: 'ok' });
  });

  it('shows a successful backend response', () => {
    httpTestingController.expectOne('/api/health').flush({ status: 'ok' });
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('Connected to Laravel (ok).');
  });

  it('shows an error when the health request fails', () => {
    httpTestingController.expectOne('/api/health').flush(
      { message: 'Service unavailable' },
      { status: 503, statusText: 'Service Unavailable' },
    );
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(
      'Unable to connect to the Laravel API.',
    );
  });
});
