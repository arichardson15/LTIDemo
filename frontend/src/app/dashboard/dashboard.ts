import { Component, inject, OnInit, signal } from '@angular/core';
import { ApiService } from '../api.service';

type ConnectionState = 'loading' | 'connected' | 'error';

@Component({
  selector: 'app-dashboard',
  templateUrl: './dashboard.html',
  styleUrl: './dashboard.scss',
})
export class DashboardComponent implements OnInit {
  private readonly apiService = inject(ApiService);

  readonly connectionState = signal<ConnectionState>('loading');
  readonly healthStatus = signal<string | null>(null);

  ngOnInit(): void {
    this.apiService.getHealth().subscribe({
      next: (response) => {
        this.healthStatus.set(response.status);
        this.connectionState.set('connected');
      },
      error: () => {
        this.connectionState.set('error');
      },
    });
  }
}
