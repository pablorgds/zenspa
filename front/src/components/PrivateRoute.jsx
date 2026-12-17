import React from 'react';
import { Navigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';

const PrivateRoute = ({ children, adminOnly = false, professionalOnly = false }) => {
    const { user, loading, isAdmin, isProfessional } = useAuth();

    if (loading) {
        return <div className="flex items-center justify-center h-screen">Carregando...</div>;
    }

    if (!user) {
        return <Navigate to="/login" />;
    }

    if (adminOnly && !isAdmin()) {
        return <Navigate to="/" />;
    }

    if (professionalOnly && !isProfessional()) {
        return <Navigate to="/" />;
    }

    return children;
};

export default PrivateRoute;
