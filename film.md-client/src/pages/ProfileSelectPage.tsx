import React, { useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import { AnimatePresence, motion } from "framer-motion";
import { ArrowLeftIcon, Edit2Icon, LockIcon, PlusIcon, Trash2Icon, XIcon } from "lucide-react";
import { useAuth } from "../contexts/AuthContext";
import { useLanguage } from "../contexts/LanguageContext";
import { ProfileAvatar } from "../components/ProfileAvatar";
import { UserProfile } from "../types";
import { BrandLogo } from '../components/BrandMark';
import { ParentalPinModal, PinProof } from "../components/ParentalPinModal";
import { isPinRequiredError, unlockStorefrontProfile } from "../lib/session";

const PROFILE_COLORS = [
  "from-blue-500 to-purple-600",
  "from-pink-500 to-rose-500",
  "from-green-400 to-emerald-600",
  "from-orange-500 to-red-500",
  "from-cyan-500 to-blue-600",
  "from-violet-500 to-purple-600",
];

/** Age limits a parent can put on an adult profile; titles above it ask for the PIN. */
const AGE_LIMITS = [
  { value: "AG", labelKey: "parental.rating_ag" },
  { value: "A.P.-12", labelKey: "parental.rating_ap12" },
  { value: "N-15", labelKey: "parental.rating_n15" },
  { value: "I.M.-18", labelKey: "parental.rating_im18" },
] as const;

interface PinPromptState {
  title?: string;
  description?: string;
  submitLabel?: string;
  allowPasswordFallback?: boolean;
  onSubmit: (proof: PinProof) => Promise<void>;
}

export function ProfileSelectPage() {
  const { user, activeProfile, selectProfile, createProfile, updateProfile, deleteProfile, setProfilePin, clearProfilePin } = useAuth();
  const { t } = useLanguage();
  const navigate = useNavigate();
  const [isManaging, setIsManaging] = useState(false);
  const [isEditorOpen, setIsEditorOpen] = useState(false);
  const [editingProfile, setEditingProfile] = useState<UserProfile | null>(null);
  const [name, setName] = useState("");
  const [avatarColor, setAvatarColor] = useState(PROFILE_COLORS[0]);
  const [isKids, setIsKids] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [pinPrompt, setPinPrompt] = useState<PinPromptState | null>(null);
  const [newPin, setNewPin] = useState("");
  const [newPinConfirm, setNewPinConfirm] = useState("");
  const [ageLimit, setAgeLimit] = useState<string>("");
  const [pinMessage, setPinMessage] = useState<string | null>(null);

  useEffect(() => {
    if (!user) {
      navigate("/");
    }
  }, [navigate, user]);

  const isCreateMode = editingProfile === null;

  const sortedProfiles = useMemo(
    () => [...(user?.profiles ?? [])].sort((left, right) => Number(right.isDefault) - Number(left.isDefault)),
    [user?.profiles],
  );
  const visibleProfiles = useMemo(() => sortedProfiles.slice(0, 3), [sortedProfiles]);

  const resetEditor = () => {
    setEditingProfile(null);
    setName("");
    setAvatarColor(PROFILE_COLORS[0]);
    setIsKids(false);
    setErrorMessage(null);
    setNewPin("");
    setNewPinConfirm("");
    setAgeLimit("");
    setPinMessage(null);
  };

  /**
   * Runs a profile change; when the API answers that the parental PIN is needed, asks for it
   * and runs the change again with it.
   */
  const withPinRetry = async (action: (pin?: string) => Promise<void>) => {
    try {
      await action();
    } catch (error) {
      if (!isPinRequiredError(error)) {
        throw error;
      }
      setPinPrompt({
        description: t("parental.required_description"),
        onSubmit: async (proof) => {
          try {
            await action(proof.pin);
          } catch (retryError) {
            throw isPinRequiredError(retryError) ? new Error(t("parental.pin_incorrect")) : retryError;
          }
          setPinPrompt(null);
        },
      });
    }
  };

  const openCreateModal = () => {
    resetEditor();
    setIsEditorOpen(true);
  };

  const openEditModal = (profile: UserProfile) => {
    setEditingProfile(profile);
    setName(profile.name);
    setAvatarColor(profile.color || PROFILE_COLORS[0]);
    setIsKids(profile.isKids);
    setErrorMessage(null);
    setNewPin("");
    setNewPinConfirm("");
    setAgeLimit(profile.maxAgeRating ?? "");
    setPinMessage(null);
    setIsEditorOpen(true);
  };

  const handleSelect = (profileId: string) => {
    if (isManaging) {
      const profile = sortedProfiles.find((item) => item.id === profileId);
      if (profile) {
        openEditModal(profile);
      }
      return;
    }

    const profile = sortedProfiles.find((item) => item.id === profileId);
    // A PIN-protected profile opens only with its PIN (the way a child stays on the kids profile).
    if (profile?.hasPin && profile.id !== activeProfile?.id) {
      setPinPrompt({
        title: t("parental.profile_locked_title", { name: profile.name }),
        description: t("parental.profile_locked_description"),
        submitLabel: t("parental.open_profile"),
        onSubmit: async (proof) => {
          await unlockStorefrontProfile(profile.id, proof.pin ?? "").catch(() => {
            throw new Error(t("parental.pin_incorrect"));
          });
          setPinPrompt(null);
          selectProfile(profileId);
          navigate("/");
        },
      });
      return;
    }

    selectProfile(profileId);
    navigate("/");
  };

  const handleSavePin = async () => {
    if (!editingProfile) {
      return;
    }
    setPinMessage(null);
    setErrorMessage(null);
    if (newPin !== "" && !/^\d{4,6}$/.test(newPin)) {
      setErrorMessage(t("parental.pin_digits"));
      return;
    }
    if (newPin !== newPinConfirm) {
      setErrorMessage(t("parental.pin_mismatch"));
      return;
    }
    const maxAgeRating = ageLimit === "" ? null : ageLimit;

    if (!editingProfile.hasPin) {
      if (newPin === "") {
        setErrorMessage(t("parental.pin_digits"));
        return;
      }
      setIsSaving(true);
      try {
        await setProfilePin(editingProfile.id, { pin: newPin, maxAgeRating });
        setEditingProfile({ ...editingProfile, hasPin: true, maxAgeRating });
        setNewPin("");
        setNewPinConfirm("");
        setPinMessage(t("parental.pin_saved"));
      } catch (error) {
        setErrorMessage(error instanceof Error ? error.message : t("profiles.save_failed"));
      } finally {
        setIsSaving(false);
      }
      return;
    }

    // Changing an existing PIN (or only the age limit) takes the current PIN first.
    const profile = editingProfile;
    setPinPrompt({
      description: t("parental.current_pin_description"),
      allowPasswordFallback: true,
      onSubmit: async (proof) => {
        const pin = newPin !== "" ? newPin : proof.pin;
        if (!pin) {
          throw new Error(t("parental.new_pin_needed"));
        }
        await setProfilePin(profile.id, { pin, maxAgeRating, currentPin: proof.pin, currentPassword: proof.password });
        setPinPrompt(null);
        setEditingProfile({ ...profile, hasPin: true, maxAgeRating });
        setNewPin("");
        setNewPinConfirm("");
        setPinMessage(t("parental.pin_saved"));
      },
    });
  };

  const handleRemovePin = () => {
    if (!editingProfile) {
      return;
    }
    const profile = editingProfile;
    setPinMessage(null);
    setPinPrompt({
      description: t("parental.remove_pin_description"),
      submitLabel: t("parental.remove_pin"),
      allowPasswordFallback: true,
      onSubmit: async (proof) => {
        await clearProfilePin(profile.id, { pin: proof.pin, currentPassword: proof.password });
        setPinPrompt(null);
        setEditingProfile({ ...profile, hasPin: false, maxAgeRating: null });
        setAgeLimit("");
        setPinMessage(t("parental.pin_removed"));
      },
    });
  };

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    setErrorMessage(null);
    setIsSaving(true);

    try {
      const payload = {
        name: name.trim(),
        avatarColor,
        avatarLabel: name.trim().charAt(0).toUpperCase(),
        isKids,
      };

      await withPinRetry(async (pin) => {
        if (editingProfile) {
          await updateProfile(editingProfile.id, { ...payload, pin });
        } else {
          await createProfile({ ...payload, pin });
        }
        setIsEditorOpen(false);
        resetEditor();
      });
    } catch (error) {
      setErrorMessage(error instanceof Error ? error.message : t("profiles.save_failed"));
    } finally {
      setIsSaving(false);
    }
  };

  const handleDelete = async (profile: UserProfile) => {
    const confirmed = window.confirm(t("profiles.delete_confirm", { name: profile.name }));
    if (!confirmed) {
      return;
    }

    setErrorMessage(null);
    setIsSaving(true);

    try {
      await withPinRetry(async (pin) => {
        await deleteProfile(profile.id, pin);
        if (editingProfile?.id === profile.id) {
          setIsEditorOpen(false);
          resetEditor();
        }
      });
    } catch (error) {
      setErrorMessage(error instanceof Error ? error.message : t("profiles.delete_failed"));
    } finally {
      setIsSaving(false);
    }
  };

  if (!user) {
    return null;
  }

  const containerVariants = {
    hidden: { opacity: 0 },
    show: {
      opacity: 1,
      transition: {
        staggerChildren: 0.1,
      },
    },
  };

  const itemVariants = {
    hidden: { opacity: 0, scale: 0.8 },
    show: { opacity: 1, scale: 1 },
  };

  return (
    <div className="flex min-h-screen flex-col items-center justify-center bg-background p-4">
      <div className="absolute left-8 top-8">
        <h1 className="text-3xl font-bold tracking-tighter text-white">
          <BrandLogo />
        </h1>
      </div>
      <button
        type="button"
        onClick={() => navigate("/")}
        className="absolute right-4 top-4 flex items-center gap-2 rounded-full border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-white transition hover:border-white/30 hover:bg-white/10 sm:right-8 sm:top-8"
      >
        <ArrowLeftIcon className="h-4 w-4" />
        {t("common.back")}
      </button>

      <motion.div initial={{ opacity: 0, y: -20 }} animate={{ opacity: 1, y: 0 }} className="mb-12 text-center">
        <h2 className="text-4xl font-medium text-white md:text-5xl">{isManaging ? t("profiles.manage") : t("profiles.who")}</h2>
        <p className="mt-3 text-sm text-gray-400">
          {isManaging ? t("profiles.manage_hint") : t("profiles.choose_hint")}
        </p>
      </motion.div>

      {errorMessage && (
        <div className="mb-6 w-full max-w-xl rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200">
          {errorMessage}
        </div>
      )}

      <motion.div
        variants={containerVariants}
        initial="hidden"
        animate="show"
        className="flex max-w-4xl flex-wrap justify-center gap-8 md:gap-12"
      >
        {visibleProfiles.map((profile) => (
          <motion.div key={profile.id} variants={itemVariants} className="group relative flex w-32 flex-col items-center">
            <div className={`relative ${isManaging ? "cursor-pointer hover:opacity-90" : ""}`}>
              <ProfileAvatar profile={profile} size="xl" onClick={() => handleSelect(profile.id)} />

              {isManaging && (
                <div className="pointer-events-none absolute inset-0 flex items-center justify-center rounded-full bg-black/50">
                  <Edit2Icon className="h-8 w-8 text-white" />
                </div>
              )}
            </div>

            <div className="mt-2 flex h-7 items-start justify-center gap-2">
              {profile.hasPin && (
                <span
                  className="flex items-center gap-1 rounded-full border border-amber-500/30 bg-amber-500/15 px-2 py-1 text-xs font-semibold text-amber-200"
                  title={t("parental.pin_active")}
                >
                  <LockIcon className="h-3 w-3" />
                  PIN
                </span>
              )}
              {profile.isKids && (
                <span className="rounded-full border border-emerald-500/30 bg-emerald-500/15 px-3 py-1 text-xs font-semibold uppercase tracking-[0.2em] text-emerald-200">
                  {t("profiles.kids_age_limit")}
                </span>
              )}
            </div>

            {isManaging && !profile.isDefault && (
              <button
                onClick={() => void handleDelete(profile)}
                disabled={isSaving}
                className="absolute -right-2 -top-2 rounded-full border border-white/10 bg-surfaceHover p-2 transition-colors hover:border-accent hover:bg-accent"
              >
                <Trash2Icon className="h-4 w-4 text-white" />
              </button>
            )}
          </motion.div>
        ))}

        {visibleProfiles.length < 3 && (
          <motion.div variants={itemVariants} className="flex flex-col items-center">
            <button
              onClick={openCreateModal}
              className="group flex h-32 w-32 items-center justify-center rounded-full border-2 border-dashed border-gray-600 transition-all duration-300 hover:border-white hover:bg-white/5"
            >
              <PlusIcon className="h-12 w-12 text-gray-600 transition-colors group-hover:text-white" />
            </button>
            <span className="mt-4 text-xl font-medium text-gray-500">{t("profiles.add")}</span>
          </motion.div>
        )}
      </motion.div>

      <motion.button
        initial={{ opacity: 0 }}
        animate={{ opacity: 1 }}
        transition={{ delay: 0.5 }}
        onClick={() => setIsManaging((value) => !value)}
        className={`mt-16 rounded border px-6 py-2 text-lg uppercase tracking-widest transition-colors ${
          isManaging
            ? "border-white bg-white text-background hover:bg-gray-200"
            : "border-gray-500 text-gray-400 hover:border-white hover:text-white"
        }`}
      >
        {isManaging ? t("profiles.done") : t("profiles.manage")}
      </motion.button>

      <AnimatePresence>
        {isEditorOpen && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              className="absolute inset-0 bg-black/80 backdrop-blur-sm"
              onClick={() => setIsEditorOpen(false)}
            />

            <motion.div
              initial={{ scale: 0.95, opacity: 0 }}
              animate={{ scale: 1, opacity: 1 }}
              exit={{ scale: 0.95, opacity: 0 }}
              className="glass-panel relative z-10 w-full max-w-md rounded-2xl border border-white/10 p-8 shadow-2xl"
            >
              <button
                onClick={() => setIsEditorOpen(false)}
                className="absolute right-4 top-4 text-gray-400 transition-colors hover:text-white"
              >
                <XIcon className="h-6 w-6" />
              </button>

              <h3 className="mb-6 text-2xl font-bold text-white">{isCreateMode ? t("profiles.add") : t("profiles.edit")}</h3>

              <form onSubmit={handleSubmit} className="space-y-6">
                <div>
                  <label className="mb-2 block text-sm font-medium text-gray-400">{t("profiles.name")}</label>
                  <input
                    type="text"
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                    className="w-full rounded-lg border border-white/10 bg-surfaceHover px-4 py-3 text-white focus:border-accent focus:outline-none"
                    placeholder={t("profiles.name")}
                    required
                  />
                </div>

                <div>
                  <label className="mb-2 block text-sm font-medium text-gray-400">{t("profiles.color_theme")}</label>
                  <div className="grid grid-cols-6 gap-2">
                    {PROFILE_COLORS.map((color) => (
                      <button
                        key={color}
                        type="button"
                        onClick={() => setAvatarColor(color)}
                        className={`h-10 w-10 rounded-full bg-gradient-to-br ${color} ${
                          avatarColor === color ? "ring-2 ring-white ring-offset-2 ring-offset-background" : ""
                        }`}
                      />
                    ))}
                  </div>
                </div>

                <div className="flex items-center justify-between rounded-lg border border-white/5 bg-surfaceHover p-4">
                  <div>
                    <h4 className="font-medium text-white">{t("profiles.kids_profile")}</h4>
                    <p className="text-xs text-gray-400">{t("profiles.kids_hint")}</p>
                  </div>
                  <button
                    type="button"
                    onClick={() => setIsKids((value) => !value)}
                    className={`relative h-6 w-12 rounded-full transition-colors ${isKids ? "bg-accentGreen" : "bg-gray-600"}`}
                  >
                    <motion.div
                      className="absolute top-0.5 h-5 w-5 rounded-full bg-white"
                      animate={{ left: isKids ? "26px" : "2px" }}
                      transition={{ type: "spring", stiffness: 500, damping: 30 }}
                    />
                  </button>
                </div>

                <button
                  type="submit"
                  disabled={isSaving}
                  className="w-full rounded-lg bg-accent py-3 font-bold text-white transition-colors hover:bg-red-700"
                >
                  {isSaving ? t("profiles.saving") : isCreateMode ? t("profiles.create") : t("profiles.save_changes")}
                </button>
              </form>

              {!isCreateMode && editingProfile && !editingProfile.isKids && (
                <div className="mt-6 space-y-3 rounded-lg border border-white/5 bg-surfaceHover p-4">
                  <div className="flex items-center gap-2">
                    <LockIcon className="h-4 w-4 text-amber-300" />
                    <h4 className="font-medium text-white">{t("parental.section_title")}</h4>
                  </div>
                  <p className="text-xs text-gray-400">
                    {editingProfile.hasPin ? t("parental.section_active") : t("parental.section_hint")}
                  </p>
                  <div className="grid grid-cols-2 gap-2">
                    <input
                      type="password"
                      inputMode="numeric"
                      autoComplete="new-password"
                      maxLength={6}
                      value={newPin}
                      onChange={(event) => setNewPin(event.target.value.replace(/\D/g, ""))}
                      placeholder={editingProfile.hasPin ? t("parental.new_pin_optional") : t("parental.new_pin")}
                      className="w-full rounded-lg border border-white/10 bg-black/30 px-3 py-2 text-white focus:border-accent focus:outline-none"
                    />
                    <input
                      type="password"
                      inputMode="numeric"
                      autoComplete="new-password"
                      maxLength={6}
                      value={newPinConfirm}
                      onChange={(event) => setNewPinConfirm(event.target.value.replace(/\D/g, ""))}
                      placeholder={t("parental.confirm_pin")}
                      className="w-full rounded-lg border border-white/10 bg-black/30 px-3 py-2 text-white focus:border-accent focus:outline-none"
                    />
                  </div>
                  <label className="block text-xs text-gray-400">
                    {t("parental.max_age_rating")}
                    <select
                      value={ageLimit}
                      onChange={(event) => setAgeLimit(event.target.value)}
                      className="mt-1 w-full rounded-lg border border-white/10 bg-black/30 px-3 py-2 text-white focus:border-accent focus:outline-none"
                    >
                      <option value="">{t("parental.no_limit")}</option>
                      {AGE_LIMITS.map((rating) => (
                        <option key={rating.value} value={rating.value}>{t(rating.labelKey)}</option>
                      ))}
                    </select>
                  </label>
                  {pinMessage && <p className="text-sm text-emerald-300">{pinMessage}</p>}
                  <div className="flex gap-2">
                    <button
                      type="button"
                      disabled={isSaving}
                      onClick={() => void handleSavePin()}
                      className="flex-1 rounded-lg bg-amber-500 py-2 text-sm font-semibold text-black transition hover:bg-amber-400 disabled:opacity-50"
                    >
                      {editingProfile.hasPin ? t("parental.save") : t("parental.enable_pin")}
                    </button>
                    {editingProfile.hasPin && (
                      <button
                        type="button"
                        disabled={isSaving}
                        onClick={handleRemovePin}
                        className="flex-1 rounded-lg border border-white/10 py-2 text-sm font-semibold text-white transition hover:bg-white/10 disabled:opacity-50"
                      >
                        {t("parental.remove_pin")}
                      </button>
                    )}
                  </div>
                </div>
              )}

              {!isCreateMode && editingProfile && !editingProfile.isDefault && (
                <button
                  type="button"
                  disabled={isSaving}
                  onClick={() => void handleDelete(editingProfile)}
                  className="mt-4 w-full rounded-lg border border-red-500/30 bg-red-500/10 py-3 font-medium text-red-200 transition-colors hover:bg-red-500/20"
                >
                  {t("profiles.delete")}
                </button>
              )}
            </motion.div>
          </div>
        )}
      </AnimatePresence>

      <ParentalPinModal
        isOpen={pinPrompt !== null}
        title={pinPrompt?.title}
        description={pinPrompt?.description}
        submitLabel={pinPrompt?.submitLabel}
        allowPasswordFallback={pinPrompt?.allowPasswordFallback}
        onSubmit={async (proof) => {
          await pinPrompt?.onSubmit(proof);
        }}
        onCancel={() => setPinPrompt(null)}
      />
    </div>
  );
}
