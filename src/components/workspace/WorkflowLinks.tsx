import { useAuth } from "@/contexts/AuthContext";
import { Link, useLocation } from "react-router-dom";
import { Button } from "@/components/ui/button";
import {workflowPermissions} from '@/auth/access';
export const workflowNames: Record<string, string> = {
  collections: "Collections",
  approvals: "Approvals & Corrections",
  floorplan: "Booth Floor Plan",
  profitability: "Exhibition Profitability",
  imports: "Client Import",
  audit: "Audit History",
  reminders: "Reminders",
  access: "Teams & Access",
  security: "Account Security",
};
export function canUseWorkflow(key: string, role: string, can?: (permission:string)=>boolean) {
  if(can) return key in workflowPermissions && (workflowPermissions[key] === null || can(workflowPermissions[key]!));
  return (
    role === "super_admin" ||
    ["security", "reminders"].includes(key) ||
    (role === "management" && key !== "access") ||
    (["collections", "profitability"].includes(key) && role === "finance") ||
    (key === "approvals" && ["sales", "finance"].includes(role)) ||
    (key === "floorplan" && ["sales", "operations"].includes(role)) ||
    (key === "imports" && role === "sales")
  );
}
export function WorkflowLinks({
  sections,
}: {
  sections?: string[];
}) {
  const { user,can } = useAuth();
  const {pathname} = useLocation();
  const related: Record<string, string[]> = {
    '/clients': ['imports'],
    '/booths': ['floorplan'],
    '/expos': ['profitability'],
    '/finance': ['collections', 'approvals', 'profitability'],
    '/tasks': ['reminders'],
    '/advanced': ['collections', 'reminders'],
    '/settings': ['access', 'audit'],
    '/profile': ['security'],
  };
  const relevant = related[pathname.replace(/\/$/, '') || '/'] || [];
  const visible = (sections || relevant).filter(key => relevant.includes(key) && canUseWorkflow(key, user?.role || '', can));
  if (!visible.length) return null;
  return (
    <nav aria-label="Related tools" className="flex flex-wrap gap-2">
      {visible.map((key) => (
          <Button key={key} variant="outline" size="sm" asChild>
            <Link to={"/workspace?section=" + key}>{workflowNames[key]}</Link>
          </Button>
        ))}
    </nav>
  );
}
