import { expect, it } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import { ProductTable } from './OrderPurchaseDetail.jsx';

const makeItem = (id) => ({ id, product_name: '中文产品名称'.repeat(25), variant_label: '颜色分类: 蓝色'.repeat(20), source_sku_id: String(id),
  product_link: `https://detail.tmall.com/item.htm?id=${id}`, shop_id: id === 3 ? '433094810' : '496732320',
  seller: `https://shop${id === 3 ? '433094810' : '496732320'}.taobao.com/category.htm?topIds=${id}`,
  quantity: 2, price_cny: '5.01', reference_subtotal_cny: '10.02', note: 'Đóng gói riêng' });

for (const count of [1, 3, 10, 20]) it(`renders ${count} products with six columns and unchanged amounts/status`, () => {
  const items = Array.from({ length: count }, (_, i) => makeItem(i + 1));
  render(<ProductTable items={items} status="purchasing" reference={false} />);
  const table = screen.getByRole('table');
  expect(within(table).getAllByRole('columnheader').map((node) => node.textContent)).toEqual(['Sản phẩm', 'Cửa hàng', 'SL', 'Đơn giá (CNY)', 'Thành tiền (CNY)', 'Trạng thái']);
  const rows = within(table).getAllByRole('row').slice(1);
  expect(rows).toHaveLength(count);
  for (const row of rows) {
    const cells = within(row).getAllByRole('cell');
    expect(cells[2]).toHaveTextContent('2');
    expect(cells[3]).toHaveTextContent('5,01 CNY');
    expect(cells[4]).toHaveTextContent('10,02 CNY');
    expect(cells[5]).toHaveTextContent('Đang mua hàng');
  }
  expect(screen.getByText(`${count >= 3 ? 2 : 1} cửa hàng`)).toBeInTheDocument();
  expect(screen.getAllByText(items[0].product_name)[0]).toHaveAttribute('title', items[0].product_name);
  for (const link of within(table).getAllByRole('link')) {
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
  }
  expect(within(table).getAllByRole('link', { name: 'Xem sản phẩm' })).toHaveLength(count);
  expect(within(table).getAllByRole('link', { name: 'Xem shop' })).toHaveLength(count);
});

it('keeps legacy shop URLs out of visible notes and omits unavailable shop links', () => {
  const historical = { ...makeItem(1), note: 'Shop URL nguồn: https://shop496732320.taobao.com/?topIds=1\nGiữ ghi chú thật' };
  const missing = { id: 2, product_name: 'Không có shop', quantity: 1, price_cny: null, product_link: 'javascript:alert(1)' };
  render(<ProductTable items={[historical, missing]} status="pending" />);
  const table = screen.getByRole('table');
  expect(table).not.toHaveTextContent('Shop URL nguồn:');
  expect(table).not.toHaveTextContent('topIds=');
  expect(screen.getByText('Giữ ghi chú thật').closest('details')).not.toHaveAttribute('open');
  expect(within(table).getAllByRole('link', { name: 'Xem shop' })).toHaveLength(1);
  expect(within(table).getAllByRole('link', { name: 'Xem sản phẩm' })).toHaveLength(1);
  expect(screen.queryByText(/cửa hàng$/)).not.toBeInTheDocument();
});
