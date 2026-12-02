// Presentation only: price and service/route identities always come from Laravel.
export const publicMethods = [{key:"normal",name:"Vận chuyển Tiêu chuẩn"},{key:"fast",name:"Vận chuyển Nhanh"}];
export function methodKey(option) {
  const code=(option.service_code || "").toLowerCase();
  const name=(option.service_name || "").normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase();
  if (["fast","express"].includes(code) || name.includes("nhanh")) return "fast";
  if (["normal","standard"].includes(code) || name.includes("tieu chuan")) return "normal";
  return `service:${option.service_id}`;
}
export function methodsFor(options) {
  const methods=[...publicMethods];
  for (const option of options) if (!methods.some((m)=>m.key===methodKey(option))) methods.push({key:methodKey(option),name:option.service_name});
  return methods;
}
