<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ClipboardList, GraduationCap, LayoutGrid, Users } from '@lucide/vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { computed } from 'vue';
import type { NavItem } from '@/types';

const page = usePage();

const mainNavItems = computed<NavItem[]>(() => [
    { title: 'Rooms', href: '/rooms', icon: LayoutGrid },
    ...(page.props.auth.user?.role === 'principal'
        ? [{ title: 'Staff', href: '/admin/staff', icon: Users }]
        : []),
    ...(['principal', 'head_teacher', 'teacher'].includes(
        page.props.auth.user?.role ?? '',
    )
        ? [{ title: 'Students', href: '/admin/students', icon: GraduationCap }]
        : []),
    ...(['principal', 'head_teacher', 'teacher'].includes(
        page.props.auth.user?.role ?? '',
    )
        ? [{ title: 'Attendance', href: '/attendance', icon: ClipboardList }]
        : []),
]);

</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
