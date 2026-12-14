import {useAuth} from '@/contexts/AuthContext';
import React from 'react';

interface PageGuardProps {
  children: React.ReactNode;
  requiredPage?: string;
  requiredPermission?: string;
  requiredRole?: string;
  fallback?: React.ReactNode;
}

export const PageGuard: React.FC<PageGuardProps> = ({
  children,
  requiredPage,
  requiredPermission,
  requiredRole,
  fallback = null
}) => {
  const {user,hasPageAccess,hasRole,can}=useAuth();
  if(!user||(requiredPermission&&!can(requiredPermission))||(requiredPage&&!hasPageAccess(requiredPage))||(requiredRole&&!hasRole(requiredRole)))return <>{fallback}</>;
  return <>{children}</>;
};