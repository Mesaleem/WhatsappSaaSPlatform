import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import ApiTesterPanel from './ApiTesterPanel';

const post = vi.hoisted(() => vi.fn());
vi.mock('../core/api/axiosInstance', () => ({ default: { post } }));

describe('ApiTesterPanel', () => {
  beforeEach(() => post.mockReset());

  it('sends the built request and shows the live response', async () => {
    post.mockResolvedValue({ data: { data: { status: 200, ok: true, time_ms: 307, size_bytes: 83, content_type: 'application/json', headers: { 'content-type': 'application/json' }, body: '{"id":1}', truncated: false, json: { id: 1, title: 'delectus' } } } });
    render(<ApiTesterPanel seed={{ url: 'https://jsonplaceholder.typicode.com/todos/1', headers: [{ key: 'X-Client', value: 'waphub' }] }} />);

    fireEvent.click(screen.getByRole('tab', { name: 'Auth' }));
    fireEvent.click(screen.getByRole('button', { name: 'Bearer Token' }));
    fireEvent.change(screen.getByLabelText('Bearer token'), { target: { value: 'tok' } });
    fireEvent.click(screen.getByRole('button', { name: /Send/ }));

    await waitFor(() => expect(post).toHaveBeenCalledWith('/whatsapp/api-connections/test', expect.objectContaining({
      method: 'GET',
      url: 'https://jsonplaceholder.typicode.com/todos/1',
      headers: [{ key: 'X-Client', value: 'waphub' }],
      auth: expect.objectContaining({ type: 'bearer', token: 'tok' }),
    })));
    expect(await screen.findByText('Status: 200')).toBeTruthy();
    expect(screen.getByText('Time: 307 ms')).toBeTruthy();
    expect(screen.getByText('Size: 83 bytes')).toBeTruthy();
    expect(screen.getByTestId('api-response-body').textContent).toContain('"title": "delectus"');
  });

  it("shows the server's reason when an address is refused", async () => {
    post.mockRejectedValue({ response: { status: 422, data: { message: 'This address cannot be called: only public internet addresses are allowed.' } } });
    render(<ApiTesterPanel />);
    fireEvent.change(screen.getByLabelText('Request URL'), { target: { value: 'http://127.0.0.1/' } });
    fireEvent.click(screen.getByRole('button', { name: /Send/ }));
    expect((await screen.findByRole('alert')).textContent).toContain('only public internet addresses');
  });
});
