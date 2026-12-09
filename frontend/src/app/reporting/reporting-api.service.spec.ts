import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ReportingApiService } from './reporting-api.service';

describe('ReportingApiService', () => {
  let service: ReportingApiService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
      ],
    });
    service = TestBed.inject(ReportingApiService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('sends normalized filters and keeps the historical page bounded', () => {
    service.resultRevisions(
      {
        assessmentId: '4',
        versionId: '9',
        dateFrom: '2026-01-01',
        dateTo: '2026-01-31',
        page: 1,
      },
      2,
    ).subscribe();

    const request = http.expectOne(
      (candidate) => candidate.url === '/api/admin/reports/result-revisions',
    );
    expect(request.request.params.get('assessment_id')).toBe('4');
    expect(request.request.params.get('version_id')).toBe('9');
    expect(request.request.params.get('date_from')).toBe('2026-01-01');
    expect(request.request.params.get('date_to')).toBe('2026-01-31');
    expect(request.request.params.get('page')).toBe('2');
    expect(request.request.params.get('per_page')).toBe('10');
    request.flush({ data: [], meta: { pagination: {}, cache: {} } });
  });
});
