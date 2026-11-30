import Header from "../components/layout/Header.jsx";
import Footer from "../components/layout/Footer.jsx";
import HeroSection from "../components/home/HeroSection.jsx";
import { HomeSections } from "../components/home/HomeSections.jsx";
import ServicesPage from "../pages/ServicesPage.jsx";
import PricingPage from "../pages/PricingPage.jsx";
import AboutPage from "../pages/AboutPage.jsx";
import HelpCenterPage from "../pages/HelpCenterPage.jsx";
import GuideDetailPage from "../pages/GuideDetailPage.jsx";
import FloatingSupport from "../components/layout/FloatingSupport.jsx";
import LoginPage from "../pages/LoginPage.jsx";
import RegisterPage from "../pages/RegisterPage.jsx";
import CustomerPortalPage from "../pages/customer/CustomerPortalPage.jsx";
import portalStyles from "../components/customer/CustomerPortal.module.css";
import AuthRecoveryPage from "../pages/AuthRecoveryPage.jsx";
import CustomerSessionProvider from "../components/auth/CustomerSessionProvider.jsx";
import { isCustomerPortalDemoPath } from "../config/customerPortal.js";

export default function App() {
  const pathname = window.location.pathname.replace(/\/+$/, "") || "/";
  const isPortal = pathname === "/tai-khoan" || pathname.startsWith("/tai-khoan/");
  let page;

  if (isPortal) {
    page = <CustomerPortalPage />;
  } else if (pathname === "/dich-vu") {
    page = <ServicesPage />;
  } else if (pathname === "/bang-gia") {
    page = <PricingPage />;
  } else if (pathname === "/gioi-thieu") {
    page = <AboutPage />;
  } else if (pathname === "/huong-dan") {
    page = <HelpCenterPage />;
  } else if (pathname.startsWith("/huong-dan/")) {
    page = <GuideDetailPage slug={pathname.split("/").pop()} />;
  } else if (pathname === "/dang-nhap") {
    page = <LoginPage />;
  } else if (pathname === "/dang-ky") {
    page = <RegisterPage />;
  } else if (pathname === "/quen-mat-khau" || pathname === "/dat-lai-mat-khau") {
    page = <AuthRecoveryPage reset={pathname === "/dat-lai-mat-khau"} />;
  } else {
    page = <><Header /><main><HeroSection /><HomeSections /></main><Footer /></>;
  }

  const content = isPortal
    ? <div className={portalStyles.theme}>{page}<FloatingSupport /></div>
    : <div className="publicSite">{page}<FloatingSupport /></div>;
  const authPage = ["/dang-nhap", "/dang-ky", "/quen-mat-khau", "/dat-lai-mat-khau"].includes(pathname);
  return authPage || isCustomerPortalDemoPath(pathname)
    ? content
    : <CustomerSessionProvider>{content}</CustomerSessionProvider>;
}
