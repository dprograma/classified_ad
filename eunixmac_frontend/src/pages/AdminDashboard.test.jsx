import React from 'react';
import { render, screen } from '@testing-library/react';
import { vi } from 'vitest';
import AdminDashboard from './AdminDashboard';

// Mock the child components to isolate the test
vi.mock('../components/admin/KpiCard', () => ({ default: (props) => <div data-testid="kpi-card">{JSON.stringify(props)}</div> }));
vi.mock('../components/admin/ActivityChart', () => ({ default: () => <div data-testid="activity-chart" /> }));
vi.mock('../components/admin/RecentEvents', () => ({ default: () => <div data-testid="recent-events" /> }));
vi.mock('../components/admin/ResourceUtilization', () => ({ default: () => <div data-testid="resource-utilization" /> }));
vi.mock('../components/admin/QuickActions', () => ({ default: () => <div data-testid="quick-actions" /> }));
vi.mock('../components/ui/DateRangePicker', () => ({ default: () => <div data-testid="date-range-picker" /> }));

describe('AdminDashboard', () => {
  it('renders the main dashboard heading', () => {
    render(<AdminDashboard />);
    expect(screen.getByText('Admin Dashboard')).toBeInTheDocument();
  });

  it('renders all the dashboard widgets', () => {
    render(<AdminDashboard />);
    expect(screen.getAllByTestId('kpi-card')).toHaveLength(4);
    expect(screen.getByTestId('activity-chart')).toBeInTheDocument();
    expect(screen.getByTestId('recent-events')).toBeInTheDocument();
    expect(screen.getByTestId('resource-utilization')).toBeInTheDocument();
    expect(screen.getByTestId('quick-actions')).toBeInTheDocument();
    expect(screen.getByTestId('date-range-picker')).toBeInTheDocument();
  });
});