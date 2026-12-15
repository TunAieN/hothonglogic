import type { ReactNode } from "react";
import { Layout, theme } from "antd";

export const ExternalOrderLayout = ({ children }: { children: ReactNode }) => {
  const { token } = theme.useToken();

  return (
    <Layout
      style={{
        minHeight: "100vh",
        background: `linear-gradient(180deg, ${token.colorBgLayout} 0%, #eef4fc 100%)`,
      }}
    >
      <Layout.Content
        style={{
          width: "100%",
          maxWidth: 1920,
          margin: "0 auto",
          padding: "24px 24px 40px",
        }}
      >
        {children}
      </Layout.Content>
    </Layout>
  );
};
