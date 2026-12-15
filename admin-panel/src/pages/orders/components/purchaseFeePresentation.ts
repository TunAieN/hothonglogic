const labels: Record<string,string> = { estimated:'Dự kiến',confirmed:'Đã xác nhận',billed:'Đã lập phiếu',waived:'Được miễn',cancelled:'Đã hủy',not_applicable:'Không áp dụng',disabled:'Chưa kích hoạt',unavailable:'Chưa xác định' };
export const feeStatusLabel = (status:string) => labels[status] || 'Chưa xác định';
export const feeStatusColors: Record<string,string> = { estimated:'gold',confirmed:'green',billed:'blue',waived:'cyan' };
export const feePercentageLabel = (value:string) => `${Number(value).toLocaleString('vi-VN',{maximumFractionDigits:8})}%`;
