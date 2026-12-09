import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, OnInit, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { finalize, forkJoin } from 'rxjs';
import { AssessmentApiService } from './assessment-api.service';
import {
  Assessment,
  AssessmentVersion,
} from './assessment.types';

@Component({
  selector: 'app-assessment-history',
  imports: [DatePipe, RouterLink],
  templateUrl: './assessment-history.html',
  styleUrl: './assessment-history.scss',
})
export class AssessmentHistoryComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly api = inject(AssessmentApiService);

  readonly assessment = signal<Assessment | null>(null);
  readonly versions = signal<AssessmentVersion[]>([]);
  readonly loading = signal(true);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  readonly notice = signal<string | null>(null);
  readonly confirmationOpen = signal(false);

  private assessmentId: number | null = null;
  private versionPage = 1;
  private versionLastPage = 1;

  ngOnInit(): void {
    const rawId = this.route.snapshot.paramMap.get('assessmentId');
    const id = Number(rawId);
    if (rawId === null || !Number.isSafeInteger(id)) {
      this.loading.set(false);
      this.error.set('The assessment could not be found.');
      return;
    }

    this.assessmentId = id;
    this.load();
  }

  load(): void {
    const id = this.assessmentId;
    if (id === null) {
      return;
    }

    this.loading.set(true);
    this.error.set(null);
    forkJoin({
      assessment: this.api.get(id),
      versions: this.api.versions(id, 1),
    })
      .pipe(finalize(() => this.loading.set(false)))
      .subscribe({
        next: ({ assessment, versions }) => {
          this.assessment.set(assessment.data);
          this.versions.set(versions.data);
          this.versionPage = versions.meta.current_page;
          this.versionLastPage = versions.meta.last_page;
        },
        error: (error: unknown) => this.error.set(this.errorMessage(error)),
      });
  }

  openVersion(version: AssessmentVersion): void {
    const id = this.assessmentId;
    if (id !== null) {
      void this.router.navigate([
        '/administrator/assessments',
        id,
        'versions',
        version.id,
      ]);
    }
  }

  createDraft(): void {
    const assessment = this.assessment();
    if (
      this.assessmentId === null ||
      assessment?.status !== 'published' ||
      assessment.active_draft_version ||
      this.busy()
    ) {
      return;
    }

    this.busy.set(true);
    this.error.set(null);
    this.api
      .createDraft(this.assessmentId)
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: (response) => this.openVersion(response.data),
        error: (error: unknown) => this.error.set(this.errorMessage(error)),
      });
  }

  beginArchive(): void {
    this.confirmationOpen.set(true);
  }

  cancelArchive(): void {
    this.confirmationOpen.set(false);
  }

  confirmArchive(): void {
    const id = this.assessmentId;
    if (id === null || this.busy()) {
      return;
    }

    this.confirmationOpen.set(false);
    this.busy.set(true);
    this.error.set(null);
    this.api
      .archive(id)
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: (response) => {
          this.assessment.set(response.data);
          this.notice.set('Assessment archived. Published history and submissions are preserved.');
          this.load();
        },
        error: (error: unknown) => this.error.set(this.errorMessage(error)),
      });
  }

  loadMoreVersions(): void {
    const id = this.assessmentId;
    if (id === null || this.busy() || this.versionPage >= this.versionLastPage) {
      return;
    }

    this.busy.set(true);
    this.api
      .versions(id, this.versionPage + 1)
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: (response) => {
          this.versions.update((current) => [...current, ...response.data]);
          this.versionPage = response.meta.current_page;
          this.versionLastPage = response.meta.last_page;
        },
        error: (error: unknown) => this.error.set(this.errorMessage(error)),
      });
  }

  hasMoreVersions(): boolean {
    return this.versionPage < this.versionLastPage;
  }

  private errorMessage(error: unknown): string {
    if (error instanceof HttpErrorResponse && error.status === 401) {
      return 'Your session has expired. Sign in again to manage assessments.';
    }

    if (error instanceof HttpErrorResponse && error.status === 409) {
      return error.error?.message ?? 'The assessment changed. Reload the page before trying again.';
    }

    return 'The assessment could not be loaded or updated. Check your connection and try again.';
  }
}
