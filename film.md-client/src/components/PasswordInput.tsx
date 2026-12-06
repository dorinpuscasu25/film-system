import React, { useState } from "react";
import { useTranslation } from "react-i18next";
import { EyeIcon, EyeOffIcon } from "lucide-react";

type PasswordInputProps = Omit<React.InputHTMLAttributes<HTMLInputElement>, "type"> & {
  /** Classes for the wrapper; the input keeps its own `className`. */
  wrapperClassName?: string;
};

/** A password field with an eye button that shows or hides what was typed. */
export function PasswordInput({ className = "", wrapperClassName = "", ...props }: PasswordInputProps) {
  const { t } = useTranslation();
  const [visible, setVisible] = useState(false);
  const label = visible ? t("auth.hide_password") : t("auth.show_password");

  return (
    <div className={`relative ${wrapperClassName}`}>
      <input {...props} type={visible ? "text" : "password"} className={`${className} !pr-12`} />
      <button
        type="button"
        onClick={() => setVisible((current) => !current)}
        aria-label={label}
        aria-pressed={visible}
        title={label}
        className="absolute inset-y-0 right-0 flex w-12 items-center justify-center text-gray-400 transition hover:text-white focus-visible:text-white focus-visible:outline-none"
      >
        {visible ? <EyeOffIcon className="h-5 w-5" aria-hidden="true" /> : <EyeIcon className="h-5 w-5" aria-hidden="true" />}
      </button>
    </div>
  );
}
