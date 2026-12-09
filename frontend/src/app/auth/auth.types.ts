export type UserRole = 'administrator' | 'evaluator' | 'student';

export interface AuthenticatedUser {
  id: number;
  name: string;
  email: string;
  role: UserRole;
}

export interface ResourceResponse<T> {
  data: T;
}

export interface LoginCredentials {
  email: string;
  password: string;
}

export function dashboardPathForRole(role: UserRole): string {
  return `/${role}`;
}
