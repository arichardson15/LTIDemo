import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { DashboardComponent } from './dashboard';

describe('DashboardComponent', () => {
  let fixture: ComponentFixture<DashboardComponent>;
  let httpTestingController: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [DashboardComponent],
      providers: [provideHttpClient(), provideHttpClientTesting()],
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
