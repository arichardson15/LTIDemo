import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { StudentDashboardComponent } from './student-dashboard';

describe('StudentDashboardComponent', () => {
  let fixture: ComponentFixture<StudentDashboardComponent>;
  let http: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [StudentDashboardComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(StudentDashboardComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => http.verify());

  it('loads published assessments and paginated personal history', () => {
    const assessments = http.expectOne((request) => request.url === '/api/student/assessments');
    expect(assessments.request.params.get('per_page')).toBe('10');
    assessments.flush({
      data: [
        {
          id: 3,
          slug: 'spanish-basics',
          title: 'Spanish basics',
          description: 'A short language assessment.',
          instructions: null,
          language_code: 'es',
          version_id: 8,
          version_number: 2,
          questions_count: 6,
        },
      ],
      links: { first: null, last: null, prev: null, next: null },
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
    });

    const history = http.expectOne((request) => request.url === '/api/student/submissions');
    expect(history.request.params.get('page')).toBe('1');
    history.flush({
      data: [
        {
          id: 20,
          assessment_id: 3,
          assessment_title: 'Spanish basics',
          assessment_version_id: 8,
          version_number: 2,
          attempt_number: 1,
          status: 'in_progress',
          started_at: '2026-01-02T10:00:00Z',
          submitted_at: null,
        },
      ],
      links: { first: null, last: null, prev: null, next: null },
      meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
    });
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('Spanish basics');
    expect(fixture.nativeElement.textContent).toContain('1 attempts');
    expect(fixture.nativeElement.textContent).toContain('Resume');
  });
});
