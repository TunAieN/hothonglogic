import type { CnPackage } from '../../shared/types';
import type { DispatchFields } from './types';

type Package = Pick<CnPackage,'id'|'weight'|'actual_length'|'actual_width'|'actual_height'>;
type Fields = Partial<{[K in keyof DispatchFields]: DispatchFields[K] | null}>;
const axes = ['actual_length','actual_width','actual_height'] as const;
const positive = (value:unknown) => typeof value === 'number' && Number.isFinite(value) && value > 0;
export function packingReference(packages:Package[]) {
  return {
    weight: packages.length && packages.every(p=>positive(p.weight)) ? packages.reduce((sum,p)=>sum+Number(p.weight),0) : null,
    volume: packages.length && packages.every(p=>axes.every(k=>positive(p[k]))) ? packages.reduce((sum,p)=>sum+Number(p.actual_length)*Number(p.actual_width)*Number(p.actual_height),0) : null,
  };
}
export function validatePacking(fields:Fields,packages:Package[],complete=false) {
  const errors:Partial<Record<keyof DispatchFields,string>>={};
  if(complete && !fields.packaging_type)errors.packaging_type='Vui lòng chọn hình thức đóng gói.';
  const numeric=['transport_container_count','actual_batch_weight','package_material_weight',...axes] as const;
  for(const key of numeric){
    const value=fields[key];
    if(value==null){if(complete)errors[key]='Vui lòng nhập đủ số liệu đóng gói.';continue;}
    if(typeof value!=='number'||!Number.isFinite(value)||value<0||(key!=='package_material_weight'&&key!=='transport_container_count'&&value<0.01)||(key!=='transport_container_count'&&value>99999999.99)) errors[key]='Số đo phải hữu hạn, từ 0,01; vật liệu đóng gói không được âm.';
    if(key==='transport_container_count'&&(!Number.isInteger(value)||value<=0||value>2147483647))errors[key]='Số bao/thùng phải là số nguyên dương.';
  }
  const reference=packingReference(packages), weight=fields.actual_batch_weight, material=fields.package_material_weight??0;
  if(positive(weight)&&Number.isFinite(material)&&material>=0){
    if(material>=Number(weight))errors.package_material_weight='Khối lượng vật liệu phải nhỏ hơn khối lượng lô thực tế.';
    if(reference.weight==null)errors.actual_batch_weight='Thiếu khối lượng gốc hợp lệ của kiện; cần cập nhật kiện trước.';
    else if(Number(weight)+0.000001<reference.weight+material)errors.actual_batch_weight='Khối lượng lô đã gồm vật liệu phải đủ tổng cân kiện và vật liệu đóng gói.';
  }
  if(axes.every(k=>positive(fields[k]))){
    const box=axes.map(k=>Number(fields[k])).sort((a,b)=>a-b);
    if(reference.volume==null) errors.actual_length='Kiện thiếu kích thước gốc hợp lệ; cần đo và cập nhật kiện trước.';
    else if(box[0]*box[1]*box[2]+0.000001<reference.volume)errors.actual_height='Thể tích đóng gói nhỏ hơn tổng thể tích các kiện nguyên vẹn.';
    if(box[0]*box[1]*box[2]/1000000>99999999.9999)errors.actual_length='Thể tích lô vượt giới hạn cho phép.';
    if(fields.transport_container_count===1&&reference.volume!=null){
      const tooLarge=packages.find(p=>axes.map(k=>Number(p[k])).sort((a,b)=>a-b).some((n,i)=>n>box[i]+0.000001));
      if(tooLarge)errors.actual_height=`Bao/thùng không chứa vừa kiện ${tooLarge.id} kể cả khi xoay chiều. Kiểm tra cả ba kích thước.`;
    }
  }
  return errors;
}
