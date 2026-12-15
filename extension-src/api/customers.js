import { graphqlRequest } from "./graphqlClient.js";

const CUSTOMERS_QUERY = `
  query($search: String, $page: Int!) {
    customers(first: 30, page: $page, filter: {search: $search}) {
      data {
        id
        code
        name
        phone
      }
      paginatorInfo {
        total
        hasMorePages
      }
    }
  }
`;

export async function fetchCustomers({ endpoint, token, search = '', page = 1 }) {
  const data = await graphqlRequest({ endpoint, query: CUSTOMERS_QUERY, token, variables: {search, page} });
  if (!data?.customers) {
    throw new Error("Không thể tải khách hàng");
  }
  return data.customers;
}
