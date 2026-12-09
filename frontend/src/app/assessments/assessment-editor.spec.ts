import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { AssessmentEditorComponent } from './assessment-editor';

describe('AssessmentEditorComponent', () => {
  let fixture: ComponentFixture<AssessmentEditorComponent>;
  let httpTestingController: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [AssessmentEditorComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        {
          provide: ActivatedRoute,
          useValue: {
            snapshot: {
              paramMap: convertToParamMap({ assessmentId: '3', versionId: '5' }),
            },
          },
        },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(AssessmentEditorComponent);
    httpTestingController = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => {
    httpTestingController.verify();
  });

  it('shows loading while the assessment and version are being fetched', () => {
    httpTestingController.expectOne('/api/admin/assessments/3');
    httpTestingController.expectOne('/api/admin/assessments/3/versions/5');

    expect(fixture.nativeElement.textContent).toContain('Loading assessment version');
  });

  it('requires confirmation and sends the expected lock version when publishing', () => {
    flushInitialAssessment();
    fixture.detectChanges();

    fixture.componentInstance.beginPublish();
    expect(fixture.componentInstance.confirmation()).toBe('publish');
    fixture.componentInstance.confirmAction();

    const publish = httpTestingController.expectOne(
      '/api/admin/assessments/3/versions/5/publish',
    );
    expect(publish.request.method).toBe('POST');
    expect(publish.request.body).toEqual({ lock_version: 1 });
    publish.flush({
      data: {
        id: 5,
        version_number: 1,
        title: 'Assessment title',
        description: null,
        instructions: null,
        language_code: 'en',
        status: 'published',
        published_at: '2026-01-02T00:00:00Z',
        discarded_at: null,
        lock_version: 2,
        questions: [],
        created_at: '2026-01-01T00:00:00Z',
        updated_at: '2026-01-02T00:00:00Z',
      },
    });
    fixture.detectChanges();

    expect(fixture.componentInstance.isReadOnly()).toBe(true);
    expect(fixture.nativeElement.textContent).toContain(
      'This version is published and read-only.',
    );
  });

  it('preserves unsaved values after a stale update and reloads only when confirmed', () => {
    flushInitialAssessment();
    fixture.detectChanges();
    fixture.componentInstance.form.controls.title.setValue('Unsaved title');
    fixture.componentInstance.saveDraft();

    const update = httpTestingController.expectOne(
      '/api/admin/assessments/3/versions/5',
    );
    expect(update.request.method).toBe('PUT');
    expect(update.request.body.lock_version).toBe(1);
    update.flush(
      { code: 'stale_version', message: 'The draft has changed.' },
      { status: 409, statusText: 'Conflict' },
    );
    fixture.detectChanges();

    expect(fixture.componentInstance.conflict()).toBe(true);
    expect(fixture.componentInstance.form.controls.title.value).toBe('Unsaved title');
    expect(fixture.nativeElement.textContent).toContain('Your current form values have not been changed.');

    fixture.componentInstance.beginReload();
    fixture.componentInstance.cancelConfirmation();
    expect(fixture.componentInstance.form.controls.title.value).toBe('Unsaved title');

    fixture.componentInstance.beginReload();
    fixture.componentInstance.confirmAction();
    flushInitialAssessment('Latest saved title');
    fixture.detectChanges();

    expect(fixture.componentInstance.form.controls.title.value).toBe('Latest saved title');
    expect(fixture.componentInstance.conflict()).toBe(false);
  });

  function flushInitialAssessment(versionTitle = 'Assessment title'): void {
    httpTestingController.expectOne('/api/admin/assessments/3').flush({
      data: {
        id: 3,
        slug: 'assessment',
        status: 'draft',
        created_at: '2026-01-01T00:00:00Z',
        updated_at: '2026-01-01T00:00:00Z',
      },
    });
    httpTestingController.expectOne('/api/admin/assessments/3/versions/5').flush({
      data: {
        id: 5,
        version_number: 1,
        title: versionTitle,
        description: null,
        instructions: null,
        language_code: 'en',
        status: 'draft',
        published_at: null,
        discarded_at: null,
        lock_version: 1,
        questions: [],
        created_at: '2026-01-01T00:00:00Z',
        updated_at: '2026-01-01T00:00:00Z',
      },
    });
  }
});
