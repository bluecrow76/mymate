import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { RoleMembers } from '../../../types';

const rolesKey = ['roles'] as const;

/** Every restricted-operator role with the operators and groups holding it. Admin-only. */
export function useRoles(enabled = true) {
    return useQuery({
        queryKey: rolesKey,
        enabled,
        queryFn: async (): Promise<RoleMembers[]> => (await apiClient.get<RoleMembers[]>('/roles')).data,
    });
}

/** Make exactly these operators and groups the role's members. */
export function useSaveRole() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ key, ...body }: RoleMembers): Promise<RoleMembers> =>
            (await apiClient.put<RoleMembers>(`/roles/${encodeURIComponent(key)}`, body)).data,
        // The grants also show on the operator and group rows and in their editors.
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: rolesKey });
            qc.invalidateQueries({ queryKey: ['users'] });
            qc.invalidateQueries({ queryKey: ['user-groups'] });
        },
    });
}
