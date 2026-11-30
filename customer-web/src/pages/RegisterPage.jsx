import { useState } from "react";
import { Eye, EyeOff, Info, LockKeyhole, Mail, Phone, UserRound, UserRoundPlus } from "lucide-react";
import Footer from "../components/layout/Footer.jsx";
import AuthLayout from "../components/auth/AuthLayout.jsx";
import SocialAuthButtons from "../components/auth/SocialLogin.jsx";
import { CustomerAuthError, registerCustomer } from "../api/customerAuth.js";
import { customerRegistrationRules } from "../config/customerRegistration.js";
import styles from "../components/auth/LoginPage.module.css";

export default function RegisterPage() {
  const [form, setForm] = useState({ name: "", phone: "", email: "", password: "", passwordConfirmation: "", acceptedTerms: false });
  const [visible, setVisible] = useState({ password: false, passwordConfirmation: false });
  const [errors, setErrors] = useState({});
  const [feedback, setFeedback] = useState("");
  const [submitting, setSubmitting] = useState(false);

  const update = (field, value) => {
    setForm((current) => ({ ...current, [field]: value }));
    setErrors((current) => ({ ...current, [field]: "" }));
    setFeedback("");
  };

  const submit = async (event) => {
    event.preventDefault();
    if (submitting) return;

    const name = form.name.trim();
    const phone = form.phone.trim();
    const email = form.email.trim();
    const nextErrors = {};
    if (!name) nextErrors.name = "Vui lòng nhập họ và tên.";
    if (!phone) nextErrors.phone = "Vui lòng nhập số điện thoại.";
    else if (!customerRegistrationRules.phonePattern.test(phone)) nextErrors.phone = "Số điện thoại không đúng định dạng hỗ trợ.";
    if (!email) nextErrors.email = "Vui lòng nhập email.";
    else if (!/^\S+@\S+\.\S+$/.test(email)) nextErrors.email = "Email không đúng định dạng.";
    if (!form.password) nextErrors.password = "Vui lòng nhập mật khẩu.";
    else if (customerRegistrationRules.passwordMinLength && form.password.length < customerRegistrationRules.passwordMinLength) nextErrors.password = `Mật khẩu cần có ít nhất ${customerRegistrationRules.passwordMinLength} ký tự.`;
    if (!form.passwordConfirmation) nextErrors.passwordConfirmation = "Vui lòng xác nhận mật khẩu.";
    else if (form.passwordConfirmation !== form.password) nextErrors.passwordConfirmation = "Mật khẩu xác nhận không khớp.";
    if (!form.acceptedTerms) nextErrors.acceptedTerms = "Vui lòng đồng ý với điều khoản sử dụng.";

    setErrors(nextErrors);
    setFeedback("");
    if (Object.keys(nextErrors).length) return;

    setSubmitting(true);
    try {
      const result = await registerCustomer({ name, phone, email, password: form.password, password_confirmation: form.passwordConfirmation, accepted_terms: form.acceptedTerms });
      const verificationRequired = result.email_verification_required !== false;
      setFeedback(
        verificationRequired && !result.verification_email_sent
          ? "Đã tạo tài khoản nhưng chưa gửi được email xác minh. Vui lòng thử gửi lại sau."
          : result.message,
      );
      setForm({ name: "", phone: "", email: "", password: "", passwordConfirmation: "", acceptedTerms: false });
    } catch (error) {
      if (error instanceof CustomerAuthError) {
        setFeedback(error.message);
        setErrors((current) => ({ ...current, ...Object.fromEntries(Object.entries(error.errors || {}).map(([key, messages]) => [key === "password_confirmation" ? "passwordConfirmation" : key, messages?.[0] || "Dữ liệu không hợp lệ."])) }));
      } else setFeedback("Không thể kết nối dịch vụ đăng ký. Vui lòng thử lại sau.");
    } finally {
      setSubmitting(false);
    }
  };

  const passwordMinLength = customerRegistrationRules.passwordMinLength;
  const passwordInput = (field, label, placeholder) => {
    const id = `register-${field}`;
    const error = errors[field];
    const describedBy = [error && `${id}-error`, field === "password" && passwordMinLength > 0 && "register-password-hint"].filter(Boolean).join(" ");
    return (
      <div className={styles.field}>
        <label htmlFor={id}>{label}</label>
        <div className={`${styles.inputGroup} ${error ? styles.inputError : ""}`}>
          <LockKeyhole aria-hidden="true" />
          <input id={id} type={visible[field] ? "text" : "password"} value={form[field]}
            onChange={(event) => update(field, event.target.value)} placeholder={placeholder}
            autoComplete="new-password" aria-invalid={Boolean(error)} aria-describedby={describedBy || undefined} />
          <button type="button" aria-label={visible[field] ? `Ẩn ${label.toLowerCase()}` : `Hiện ${label.toLowerCase()}`}
            aria-pressed={visible[field]} onClick={() => setVisible((current) => ({ ...current, [field]: !current[field] }))}>
            {visible[field] ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />}
          </button>
        </div>
        {error && <p className={styles.fieldError} id={`${id}-error`}>{error}</p>}
      </div>
    );
  };

  return (
    <>
      <AuthLayout mode="register">
        <div className={styles.formSide}>
          <div className={styles.formHeading}>
            <h1 id="auth-title">Đăng ký tài khoản</h1>
            <p>Chỉ vài bước đơn giản để bắt đầu nhập hàng cùng VietTrung Order!</p>
          </div>
          <form className={styles.registerForm} onSubmit={submit} noValidate aria-busy={submitting}>
            <div className={styles.fieldRow}>
              <div className={styles.field}>
                <label htmlFor="register-name">Họ và tên</label>
                <div className={`${styles.inputGroup} ${errors.name ? styles.inputError : ""}`}>
                  <UserRound aria-hidden="true" />
                  <input id="register-name" value={form.name} onChange={(event) => update("name", event.target.value)}
                    placeholder="Nhập họ và tên" autoComplete="name" aria-invalid={Boolean(errors.name)}
                    aria-describedby={errors.name ? "register-name-error" : undefined} />
                </div>
                {errors.name && <p className={styles.fieldError} id="register-name-error">{errors.name}</p>}
              </div>
              <div className={styles.field}>
                <label htmlFor="register-phone">Số điện thoại</label>
                <div className={`${styles.inputGroup} ${errors.phone ? styles.inputError : ""}`}>
                  <Phone aria-hidden="true" />
                  <input id="register-phone" type="tel" inputMode="tel" value={form.phone} onChange={(event) => update("phone", event.target.value)}
                    placeholder="Nhập số điện thoại" autoComplete="tel" aria-invalid={Boolean(errors.phone)}
                    aria-describedby={errors.phone ? "register-phone-error" : "register-phone-hint"} />
                </div>
                {errors.phone && <p className={styles.fieldError} id="register-phone-error">{errors.phone}</p>}
              </div>
              {!errors.phone && <p className={`${styles.fieldHint} ${styles.phoneHint}`} id="register-phone-hint">{customerRegistrationRules.phoneHint}</p>}
            </div>
            <div className={styles.field}>
              <label htmlFor="register-email">Email</label>
              <div className={`${styles.inputGroup} ${errors.email ? styles.inputError : ""}`}>
                <Mail aria-hidden="true" />
                <input id="register-email" type="email" value={form.email} onChange={(event) => update("email", event.target.value)}
                  placeholder="Nhập email của bạn" autoComplete="email" aria-invalid={Boolean(errors.email)}
                  aria-describedby={errors.email ? "register-email-error" : undefined} />
              </div>
              {errors.email && <p className={styles.fieldError} id="register-email-error">{errors.email}</p>}
            </div>
            <div className={styles.fieldRow}>
              {passwordInput("password", "Mật khẩu", "Tạo mật khẩu")}
              {passwordInput("passwordConfirmation", "Xác nhận mật khẩu", "Nhập lại mật khẩu")}
              {passwordMinLength > 0 && (
                <p className={styles.passwordHint} id="register-password-hint">
                  <Info size={17} aria-hidden="true" /> <span>Mật khẩu tối thiểu {passwordMinLength} ký tự.</span>
                </p>
              )}
            </div>
            <div className={styles.terms}>
              <label className={styles.checkbox}>
                <input type="checkbox" checked={form.acceptedTerms} onChange={(event) => update("acceptedTerms", event.target.checked)}
                  aria-invalid={Boolean(errors.acceptedTerms)}
                  aria-describedby={errors.acceptedTerms ? "register-terms-error" : !customerRegistrationRules.legalDocumentsAvailable ? "register-terms-note" : undefined} />
                Tôi đồng ý với Điều khoản sử dụng và Chính sách bảo mật của VietTrung Order.
              </label>
              {!customerRegistrationRules.legalDocumentsAvailable && <small id="register-terms-note">Tài liệu pháp lý chính thức đang được cập nhật.</small>}
              {errors.acceptedTerms && <p className={styles.fieldError} id="register-terms-error">{errors.acceptedTerms}</p>}
            </div>
            <button className={styles.submit} type="submit" disabled={submitting}>
              {submitting ? <><span className={styles.spinner} />Đang kiểm tra...</> : <><UserRoundPlus size={19} aria-hidden="true" /> Đăng ký tài khoản</>}
            </button>
            {feedback && <p className={styles.feedback} role="alert">{feedback}</p>}
          </form>
          <SocialAuthButtons mode="register" />
          <p className={styles.registerPrompt}>Đã có tài khoản? <a href="/dang-nhap">Đăng nhập ngay</a></p>
        </div>
      </AuthLayout>
      <Footer />
    </>
  );
}
