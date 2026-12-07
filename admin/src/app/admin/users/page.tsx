"use client";

/**
 * AUTH-4: Super Admin manages admin users (create, edit, activate,
 * deactivate). Role restriction itself is enforced server-side
 * (admin.role:super_admin on every /api/admin-users route) — a regular
 * Admin hitting this page just sees every action fail with a 403 from
 * the API, surfaced as the same error banner as any other failure.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { Pencil as PencilIcon } from "@primeicons/react/pencil";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type AdminUser,
  listAdminUsers,
  createAdminUser,
  updateAdminUser,
  updateAdminUserStatus,
  requireAdminUserMfa,
} from "@/lib/admin-users";
import AdminUserFormModal, {
  type AdminUserFormSubmitValues,
} from "@/components/admin-users/AdminUserFormModal";

/** ADR-121: the account's MFA state as shown in the table. */
const MFA_TAG: Record<AdminUser["mfa_status"], { label: string; severity: "success" | "warn" | "secondary" }> = {
  active: { label: "On", severity: "success" },
  pending: { label: "Awaiting setup", severity: "warn" },
  none: { label: "Off", severity: "secondary" },
};

export default function AdminUsersPage() {
  const router = useRouter();
  // Read in an effect, not render body — browser storage isn't available
  // during SSR, and reading it directly during render caused the known
  // hydration mismatch on other screens (see UserDropdown.tsx). Fixed
  // here as part of standardizing on this pattern, 2026-07-25 audit.
  const session = useClientSession();

  const [isModalOpen, setIsModalOpen] = useState(false);
  const [editingUser, setEditingUser] = useState<AdminUser | null>(null);
  const [statusUpdatingId, setStatusUpdatingId] = useState<number | null>(null);

  const list = useListQuery(session ? "admin-users" : null, listAdminUsers);
  const users = list.data;
  const error = listErrorMessage(list.error, "Could not load admin users.");
  const refreshUsers = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function openCreateModal() {
    setEditingUser(null);
    setIsModalOpen(true);
  }

  function openEditModal(user: AdminUser) {
    setEditingUser(user);
    setIsModalOpen(true);
  }

  async function handleFormSubmit(values: AdminUserFormSubmitValues) {
    if (!session) return;

    if (editingUser) {
      await updateAdminUser(editingUser.id, values);
      notify.success("Admin user updated");
    } else {
      await createAdminUser(values);
      notify.success("Admin user created");
    }

    setIsModalOpen(false);
    refreshUsers();
  }

  async function handleRequireMfa(user: AdminUser) {
    setStatusUpdatingId(user.id);
    try {
      await requireAdminUserMfa(user.id);
      notify.success("MFA required", `${user.email} must set up MFA on next login.`);
      refreshUsers();
    } catch (err) {
      notify.error("Could not require MFA", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setStatusUpdatingId(null);
    }
  }

  async function handleToggleStatus(user: AdminUser) {
    if (!session) return;
    setStatusUpdatingId(user.id);

    try {
      await updateAdminUserStatus(user.id, !user.is_active);
      notify.success(user.is_active ? "Admin user deactivated" : "Admin user activated");
      refreshUsers();
    } catch (err) {
      notify.error("Could not update status", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setStatusUpdatingId(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Admin Users</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Create, edit, activate, or deactivate Super Admin and Admin accounts. &ldquo;Require MFA&rdquo; is
            one-way: the account sets up Google Authenticator at its next login.
          </p>
        </div>
        <Button size="small" className="shrink-0 whitespace-nowrap" onClick={openCreateModal}>
          <PlusIcon />
          Add Admin
        </Button>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={users ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                      Name
                    </DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                      Email
                    </DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                      Role
                    </DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                      Status
                    </DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                      MFA
                    </DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                      Actions
                    </DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const user = item as unknown as AdminUser;
                    const isSelf = user.id === session?.id;
                    return (
                      <DataTableRow key={user.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                          {user.name}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {user.email}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={user.role === "super_admin" ? undefined : "secondary"}>
                            {user.role === "super_admin" ? "Super Admin" : "Admin"}
                          </Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={user.is_active ? "success" : "danger"}>
                            {user.is_active ? "Active" : "Inactive"}
                          </Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={MFA_TAG[user.mfa_status].severity}>{MFA_TAG[user.mfa_status].label}</Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex items-center gap-3">
                            <button
                              onClick={() => openEditModal(user)}
                              aria-label={`Edit ${user.name}`}
                              className="text-ink-muted hover:text-cyan-ink"
                            >
                              <PencilIcon className="h-5 w-5" />
                            </button>
                            <Button
                              size="small"
                              variant={user.is_active ? undefined : "outlined"}
                              severity={user.is_active ? "danger" : undefined}
                              disabled={isSelf || statusUpdatingId === user.id}
                              onClick={() => handleToggleStatus(user)}
                            >
                              {isSelf ? "You" : user.is_active ? "Deactivate" : "Activate"}
                            </Button>
                            {user.mfa_status === "none" && (
                              <Button
                                size="small"
                                variant="outlined"
                                disabled={statusUpdatingId === user.id}
                                onClick={() => handleRequireMfa(user)}
                              >
                                Require MFA
                              </Button>
                            )}
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {users?.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">
              No admin users yet.
            </p>
          )}
        </div>
      </div>

      <AdminUserFormModal
        isOpen={isModalOpen}
        onClose={() => setIsModalOpen(false)}
        onSubmit={handleFormSubmit}
        editingUser={editingUser}
      />
    </div>
  );
}
