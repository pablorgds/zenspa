import React, { createContext, useContext, useEffect, useState } from "react";
import { api } from "../services/api";

const AuthContext = createContext();

export const AuthProvider = ({ children }) => {
    const [user, setUser] = useState(() => {
        const storedUser = localStorage.getItem("user");
        const token = localStorage.getItem("token");
        if (storedUser && token) {
            return JSON.parse(storedUser);
        }
        return null;
    });
    // True while the stored login is being checked against GET /user, so a route that
    // depends on a fresh user (a link added or removed after login) does not decide early.
    const [loading, setLoading] = useState(() => Boolean(localStorage.getItem("token")));

    useEffect(() => {
        if (!localStorage.getItem("token")) return undefined;
        let active = true;
        api.getMe()
            .then((fresh) => {
                if (!active) return;
                localStorage.setItem("user", JSON.stringify(fresh));
                setUser(fresh);
            })
            .catch((err) => {
                if (!active || err?.status !== 401) return;
                localStorage.removeItem("token");
                localStorage.removeItem("user");
                setUser(null);
            })
            .finally(() => {
                if (active) setLoading(false);
            });
        return () => {
            active = false;
        };
    }, []);

    const login = async (email, password) => {
        const data = await api.login(email, password);
        if (data.user) {
            setUser(data.user);
            return { success: true };
        }
        return { success: false, message: data.message || "Erro ao fazer login" };
    };

    const register = async (name, email, password, passwordConfirmation) => {
        const data = await api.register(name, email, password, passwordConfirmation);
        if (data.user) {
            setUser(data.user);
            return { success: true };
        }
        return { success: false, message: data.message || "Erro ao registrar" };
    };

    const logout = async () => {
        await api.logout();
        setUser(null);
        localStorage.removeItem("token");
        localStorage.removeItem("user");
    };

    const isAdmin = () => {
        return user && (user.is_admin === 1 || user.is_admin === true);
    };

    const isProfessional = () => {
        return Boolean(user) && user.professional_id !== null && user.professional_id !== undefined;
    };

    return (
        <AuthContext.Provider value={{ user, loading, login, logout, register, isAdmin, isProfessional }}>
            {children}
        </AuthContext.Provider>
    );
};

// eslint-disable-next-line react-refresh/only-export-components
export const useAuth = () => useContext(AuthContext);
