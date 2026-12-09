import { Routes } from '@angular/router';
import { roleGuard, guestGuard } from './auth/auth.guards';
import { DashboardComponent } from './dashboard/dashboard';
import { ForbiddenComponent } from './forbidden/forbidden.component';
import { LoginComponent } from './login/login.component';
import { AssessmentEditorComponent } from './assessments/assessment-editor';
import { AssessmentHistoryComponent } from './assessments/assessment-history';
import { AssessmentListComponent } from './assessments/assessment-list';
import { StudentDashboardComponent } from './student/student-dashboard';
import { StudentAssessmentInstructionsComponent } from './student/student-assessment-instructions';
import { StudentAttemptComponent, pendingStudentAnswerGuard } from './student/student-attempt';
import { StudentSubmissionCompleteComponent } from './student/student-submission-complete';
import { ReportingDashboardComponent } from './reporting/reporting-dashboard';

export const routes: Routes = [
  { path: '', pathMatch: 'full', redirectTo: 'login' },
  { path: 'login', component: LoginComponent, canActivate: [guestGuard] },
  {
    path: 'administrator/assessments',
    canActivate: [roleGuard('administrator')],
    children: [
      { path: '', component: AssessmentListComponent },
      { path: 'new', component: AssessmentEditorComponent },
      { path: ':assessmentId', component: AssessmentHistoryComponent },
      {
        path: ':assessmentId/versions/:versionId',
        component: AssessmentEditorComponent,
      },
    ],
  },
  {
    path: 'administrator',
    component: DashboardComponent,
    canActivate: [roleGuard('administrator')],
  },
  {
    path: 'administrator/reports',
    component: ReportingDashboardComponent,
    canActivate: [roleGuard('administrator')],
  },
  {
    path: 'evaluator',
    component: DashboardComponent,
    canActivate: [roleGuard('evaluator')],
  },
  {
    path: 'student',
    canActivate: [roleGuard('student')],
    children: [
      { path: '', component: StudentDashboardComponent },
      { path: 'assessments/:assessmentId', component: StudentAssessmentInstructionsComponent },
      {
        path: 'submissions/:submissionId',
        component: StudentAttemptComponent,
        canDeactivate: [pendingStudentAnswerGuard],
      },
      {
        path: 'submissions/:submissionId/complete',
        component: StudentSubmissionCompleteComponent,
      },
    ],
  },
  { path: 'forbidden', component: ForbiddenComponent },
  { path: '**', redirectTo: 'login' },
];
