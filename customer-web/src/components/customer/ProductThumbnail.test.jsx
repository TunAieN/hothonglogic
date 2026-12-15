import { fireEvent, render, screen } from '@testing-library/react';
import { expect, it } from 'vitest';
import ProductThumbnail from './ProductThumbnail.jsx';

it('omits the localhost Referer for the real reported alicdn gallery asset without rewriting its URL', () => {
  const src = 'https://cbu01.alicdn.com/img/ibank/O1CN01LjDWhj1HSIZjEEi8R_!!2222675270756-0-cib.jpg';
  render(<ProductThumbnail src={src} />);
  expect(screen.getByRole('img')).toHaveAttribute('src', src);
  expect(screen.getByRole('img')).toHaveAttribute('referrerpolicy', 'no-referrer');
  fireEvent.error(screen.getByRole('img'));
  expect(screen.getByRole('img', { name: 'Chưa có ảnh sản phẩm' })).toBeInTheDocument();
});

it('leaves unrelated hosts and URLs unchanged', () => {
  render(<ProductThumbnail src="https://img.example.test/a.jpg?quality=90" />);
  expect(screen.getByRole('img')).not.toHaveAttribute('referrerpolicy');
  expect(screen.getByRole('img')).toHaveAttribute('src', 'https://img.example.test/a.jpg?quality=90');
});
