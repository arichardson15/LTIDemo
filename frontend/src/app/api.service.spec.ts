import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ApiService } from './api.service';

describe('ApiService', () => {
  let apiService: ApiService;
  let httpTestingController: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });

    apiService = TestBed.inject(ApiService);
    httpTestingController = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpTestingController.verify();
  });

  it('requests the health endpoint using a relative API URL', () => {
    apiService.getHealth().subscribe((response) => {
      expect(response.status).toBe('ok');
    });

    const request = httpTestingController.expectOne('/api/health');

    expect(request.request.method).toBe('GET');
    request.flush({ status: 'ok' });
  });
});
