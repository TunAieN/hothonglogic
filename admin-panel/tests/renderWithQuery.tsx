import React from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render as baseRender, type RenderOptions } from '@testing-library/react';

/** Match Refine's query-provider boundary without sharing cache between tests. */
export function render(ui: React.ReactNode, options?: RenderOptions) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  const Outer = options?.wrapper;
  return baseRender(ui, { ...options, wrapper: ({ children }) => <QueryClientProvider client={client}>{Outer ? <Outer>{children}</Outer> : children}</QueryClientProvider> });
}
