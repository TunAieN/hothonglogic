type ApiError = { response?: {status?:number;errors?:Array<{message?:string;extensions?:{reference?:string;validation?:Record<string,string[]>}}> } };
const unknown = 'Chưa thể xử lý yêu cầu. Bản nháp và giỏ hàng được giữ nguyên. Kiểm tra trạng thái đơn trước khi gửi lại.';
export function staffCheckoutError(reason: unknown): string {
 const response=(reason as ApiError)?.response;
 if(response?.errors?.length)return response.errors.map(row=>{
  const validation=row.extensions?.validation;
  const message=validation && Object.keys(validation).length?Object.values(validation).flat().join(' · '):row.message;
  const safe=message && !/Internal server error|SQLSTATE|\b(?:SELECT|INSERT INTO|UPDATE\s+\w+\s+SET)\b|Bearer\s|stacktrace/i.test(message)?message:unknown;
  return row.extensions?.reference && !safe.includes(row.extensions.reference)?`${safe} Mã hỗ trợ: ${row.extensions.reference}`:safe;
 }).join(' · ');
 if(response?.status===401)return 'Phiên đăng nhập đã hết hạn. Đăng nhập lại để tiếp tục; bản nháp được giữ nguyên.';
 if(response?.status===403)return 'Bạn chưa được phép thực hiện thao tác này. Bản nháp được giữ nguyên.';
 const message=reason instanceof Error?reason.message:'';
 if(/Failed to fetch|NetworkError|network request failed/i.test(message))return 'Mất kết nối máy chủ. Bản nháp được giữ nguyên; đối chiếu trạng thái đơn trước khi gửi lại.';
 return message && !/Internal server error|SQLSTATE|Bearer\s|stacktrace|\{"(?:response|request)"/i.test(message)?message:unknown;
}
