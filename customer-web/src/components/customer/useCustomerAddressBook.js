import { useCallback, useEffect, useState } from 'react';
import { getCustomerAddresses } from '../../api/customerPortal.js';

export function useCustomerAddressBook(open = true) {
  const [addresses, setAddresses] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const value = await getCustomerAddresses();
      setAddresses(value.addresses || []);
    } catch (reason) {
      setError(reason?.message || 'Không thể xử lý địa chỉ. Vui lòng thử lại.');
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => { if (open) void Promise.resolve().then(load); }, [load, open]);
  return { addresses, loading, error, load };
}
