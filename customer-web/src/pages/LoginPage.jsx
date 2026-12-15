import { useState } from "react";
import { Eye, EyeOff, LockKeyhole, LogIn, Mail } from "lucide-react";
import SocialAuthButtons from "../components/auth/SocialLogin.jsx";
import { CustomerAuthError, loginCustomer } from "../api/customerAuth.js";
import { notifyCustomerSessionChange } from "../components/auth/customerSessionContext.js";
import { customerPortalDemoRoutes, customerPortalRuntime } from "../config/customerPortal.js";
import styles from "../components/auth/LoginPage.module.css";

export default function LoginPage({ onBusyChange, onSwitch }) {
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [errors, setErrors] = useState({});
  const [feedback, setFeedback] = useState("");

  const submit = async (event) => {
    event.preventDefault();
    if (submitting) return;

    if (customerPortalRuntime.demoEnabled) {
      setErrors({});
      setFeedback("");
      window.location.assign(customerPortalDemoRoutes.overview);
      return;
    }

    const normalizedEmail = email.trim();
    const nextErrors = {};
    if (!normalizedEmail) nextErrors.email = "Vui lòng nhập email đăng nhập.";
    else if (!/^\S+@\S+\.\S+$/.test(normalizedEmail)) nextErrors.email = "Email chưa đúng định dạng.";
    if (!password) nextErrors.password = "Vui lòng nhập mật khẩu.";

    setErrors(nextErrors);
    setFeedback("");
    if (Object.keys(nextErrors).length) return;

    const requested = new URLSearchParams(window.location.search).get("redirect");
    const destination = requested && requested.startsWith("/tai-khoan") && !requested.startsWith("//") ? requested : "/tai-khoan";
    onBusyChange?.(true);
    setSubmitting(true);
    try {
      await loginCustomer({ email: normalizedEmail, password });
      notifyCustomerSessionChange();
      window.location.assign(destination);
    } catch (error) {
      setFeedback(error instanceof CustomerAuthError ? error.message : "Không thể kết nối dịch vụ đăng nhập. Vui lòng thử lại sau.");
    } finally {
      setSubmitting(false);
      onBusyChange?.(false);
    }
  };

  const demoMode = customerPortalRuntime.demoEnabled;

  return (
    <div className={styles.modalForm}>
      {demoMode && <p className={styles.demoLoginNotice} role="status">Chế độ xem trước đang bật. Không cần nhập tài khoản và không gọi API xác thực.</p>}
      <form onSubmit={submit} noValidate aria-busy={submitting}>
        <div className={styles.field}>
          <label htmlFor="login-email">Email</label>
          <div className={`${styles.inputGroup} ${errors.email ? styles.inputError : ""}`}>
            <Mail aria-hidden="true" />
            <input id="login-email" type="email" value={email} autoComplete="email" disabled={demoMode}
              placeholder={demoMode ? "Không cần nhập trong chế độ Demo" : "Nhập email của bạn"}
              aria-invalid={Boolean(errors.email)} aria-describedby={errors.email ? "login-email-error" : undefined}
              onChange={(event) => { setEmail(event.target.value); setErrors((value) => ({ ...value, email: "" })); setFeedback(""); }} />
          </div>
          {errors.email && <p className={styles.fieldError} id="login-email-error">{errors.email}</p>}
        </div>
        <div className={styles.field}>
          <label htmlFor="login-password">Mật khẩu</label>
          <div className={`${styles.inputGroup} ${errors.password ? styles.inputError : ""}`}>
            <LockKeyhole aria-hidden="true" />
            <input id="login-password" type={showPassword ? "text" : "password"} value={password}
              autoComplete="current-password" disabled={demoMode}
              placeholder={demoMode ? "Không cần nhập trong chế độ Demo" : "Nhập mật khẩu"}
              aria-invalid={Boolean(errors.password)} aria-describedby={errors.password ? "login-password-error" : undefined}
              onChange={(event) => { setPassword(event.target.value); setErrors((value) => ({ ...value, password: "" })); setFeedback(""); }} />
            <button type="button" aria-label={showPassword ? "Ẩn mật khẩu" : "Hiện mật khẩu"}
              aria-pressed={showPassword} disabled={demoMode} onClick={() => setShowPassword((value) => !value)}>
              {showPassword ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />}
            </button>
          </div>
          {errors.password && <p className={styles.fieldError} id="login-password-error">{errors.password}</p>}
        </div>
        <a className={styles.recoveryLink} href="/quen-mat-khau">Quên mật khẩu?</a>
        <button className={styles.submit} type="submit" disabled={submitting}>
          {submitting ? <><span className={styles.spinner} />Đang kiểm tra...</> : demoMode
            ? "Vào Dashboard Demo" : <><LogIn size={19} aria-hidden="true" /> Đăng nhập</>}
        </button>
        {feedback && <p className={styles.feedback} role="alert">{feedback}</p>}
      </form>
      <SocialAuthButtons />
      <p className={styles.registerPrompt}>Chưa có tài khoản? <button type="button" disabled={submitting} onClick={onSwitch}>Đăng ký ngay</button></p>
    </div>
  );
}
