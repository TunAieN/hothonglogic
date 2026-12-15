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
import AuthModal from "../components/auth/AuthModal.jsx";
import useAuthModal from "../components/auth/useAuthModal.js";
import CustomerPortalPage from "../pages/customer/CustomerPortalPage.jsx";
import portalStyles from "../components/customer/CustomerPortal.module.css";
import AuthRecoveryPage from "../pages/AuthRecoveryPage.jsx";
import CustomerSessionProvider from "../components/auth/CustomerSessionProvider.jsx";
import { isCustomerPortalDemoPath } from "../config/customerPortal.js";

export default function App() {
  const auth = useAuthModal();
  const { pathname } = auth;
  const isPortal = pathname === "/tai-khoan" || pathname.startsWith("/tai-khoan/");
  const isRecovery = pathname === "/quen-mat-khau" || pathname === "/dat-lai-mat-khau";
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
  } else if (isRecovery) {
    page = <AuthRecoveryPage reset={pathname === "/dat-lai-mat-khau"} />;
  } else {
    page = <><Header /><main><HeroSection /><HomeSections /></main><Footer /></>;
  }

  const content = isPortal
    ? <div className={portalStyles.theme}>{page}<FloatingSupport /></div>
    : <div className="publicSite" onClick={isRecovery ? undefined : auth.openFromLink}>{page}<FloatingSupport /></div>;
  return isRecovery || isCustomerPortalDemoPath(pathname)
    ? content
    : <CustomerSessionProvider>
        {content}
        {auth.mode && <AuthModal mode={auth.mode} trigger={auth.trigger}
          onSelect={auth.selectMode} onClose={auth.close} onBusyChange={auth.updateBusy} />}
      </CustomerSessionProvider>;
}
