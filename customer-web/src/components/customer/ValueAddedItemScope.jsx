export default function ValueAddedItemScope({ name, items, positions, onChange }) {
  if (items.length < 2 && positions == null) return null;
  return <fieldset>
    <legend>Phạm vi {name}</legend>
    <label><input type="checkbox" checked={positions == null}
      onChange={event => onChange(event.target.checked ? null : [])} /> Áp dụng toàn đơn</label>
    {positions != null && <>
      {items.map((label, index) => <label key={index}>
        <input type="checkbox" checked={positions.includes(index)} onChange={event =>
          onChange(event.target.checked ? [...positions, index].sort((a, b) => a - b) : positions.filter(position => position !== index))
        } /> {index + 1}. {label || 'Sản phẩm chưa đặt tên'}
      </label>)}
      {positions.length === 0 && <p>Chọn ít nhất một sản phẩm.</p>}
      <p>Nếu kiện chứa cả sản phẩm ngoài phạm vi, kho cần khách xác nhận trước khi gia cố toàn kiện.</p>
    </>}
  </fieldset>;
}
