import { render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../services/api";
import Header from "../components/layout/Header";
import PrivateRoute from "../components/PrivateRoute";
import { AuthProvider, useAuth } from "./AuthContext";

vi.mock("../services/api", () => ({
    api: {
        getMe: vi.fn(),
        login: vi.fn(),
        logout: vi.fn(),
        register: vi.fn(),
    },
}));

const stored = { id: 4, name: "Ana Souza", email: "ana@example.com", is_admin: 0, professional_id: null };

function seedLogin(user = stored) {
    localStorage.setItem("token", "tok");
    localStorage.setItem("user", JSON.stringify(user));
}

function Probe() {
    const { user, loading, isProfessional } = useAuth();
    return (
        <div>
            <span data-testid="state">{loading ? "loading" : "ready"}</span>
            <span data-testid="pid">{String(user?.professional_id ?? "none")}</span>
            <span data-testid="prof">{String(isProfessional())}</span>
        </div>
    );
}

function renderProbe() {
    return render(<AuthProvider><Probe /></AuthProvider>);
}

beforeEach(() => {
    vi.clearAllMocks();
    localStorage.clear();
});

afterEach(() => {
    localStorage.clear();
});

describe("auth_refreshes_the_stored_user", () => {
    it("replaces_the_stored_user_when_a_link_was_added", async () => {
        seedLogin();
        api.getMe.mockResolvedValue({ ...stored, professional_id: 8 });

        renderProbe();

        await waitFor(() => expect(screen.getByTestId("state").textContent).toBe("ready"));
        expect(screen.getByTestId("pid").textContent).toBe("8");
        expect(screen.getByTestId("prof").textContent).toBe("true");
        expect(JSON.parse(localStorage.getItem("user")).professional_id).toBe(8);
    });

    it("drops_the_link_when_it_was_removed", async () => {
        seedLogin({ ...stored, professional_id: 8 });
        api.getMe.mockResolvedValue({ ...stored, professional_id: null });

        renderProbe();

        await waitFor(() => expect(screen.getByTestId("state").textContent).toBe("ready"));
        expect(screen.getByTestId("prof").textContent).toBe("false");
    });

    it("is_loading_until_the_answer_arrives", async () => {
        seedLogin();
        api.getMe.mockReturnValue(new Promise(() => {}));

        renderProbe();

        expect(screen.getByTestId("state").textContent).toBe("loading");
    });

    it("clears_the_login_on_401", async () => {
        seedLogin();
        api.getMe.mockRejectedValue(Object.assign(new Error("Sessão expirada."), { status: 401 }));

        renderProbe();

        await waitFor(() => expect(screen.getByTestId("state").textContent).toBe("ready"));
        expect(localStorage.getItem("token")).toBeNull();
        expect(localStorage.getItem("user")).toBeNull();
        expect(screen.getByTestId("pid").textContent).toBe("none");
    });

    it("keeps_the_stored_user_when_the_request_fails_for_another_reason", async () => {
        seedLogin({ ...stored, professional_id: 8 });
        api.getMe.mockRejectedValue(new Error("Failed to fetch"));

        renderProbe();

        await waitFor(() => expect(screen.getByTestId("state").textContent).toBe("ready"));
        expect(screen.getByTestId("pid").textContent).toBe("8");
        expect(localStorage.getItem("token")).toBe("tok");
    });

    it("does_not_call_the_api_without_a_token", () => {
        renderProbe();

        expect(api.getMe).not.toHaveBeenCalled();
        expect(screen.getByTestId("state").textContent).toBe("ready");
    });
});

describe("professional_route_and_header_link", () => {
    function renderApp(path) {
        return render(
            <AuthProvider>
                <MemoryRouter initialEntries={[path]}>
                    <Header />
                    <Routes>
                        <Route path="/" element={<p>home</p>} />
                        <Route path="/login" element={<p>login page</p>} />
                        <Route path="/agenda" element={<PrivateRoute professionalOnly><p>agenda page</p></PrivateRoute>} />
                    </Routes>
                </MemoryRouter>
            </AuthProvider>,
        );
    }

    it("lets_a_linked_user_in_and_shows_minha_agenda", async () => {
        seedLogin({ ...stored, professional_id: 8 });
        api.getMe.mockResolvedValue({ ...stored, professional_id: 8 });

        renderApp("/agenda");

        expect(await screen.findByText("agenda page")).toBeTruthy();
        expect(screen.getByRole("link", { name: "Minha agenda" })).toBeTruthy();
    });

    it("sends_a_user_without_link_home_and_hides_the_link", async () => {
        seedLogin();
        api.getMe.mockResolvedValue(stored);

        renderApp("/agenda");

        expect(await screen.findByText("home")).toBeTruthy();
        expect(screen.queryByRole("link", { name: "Minha agenda" })).toBeNull();
    });

    it("sends_a_guest_to_login", async () => {
        renderApp("/agenda");

        expect(await screen.findByText("login page")).toBeTruthy();
    });

    it("waits_for_the_refresh_before_deciding_so_a_new_link_works_on_a_direct_load", async () => {
        seedLogin(); // stored user still has no link
        api.getMe.mockResolvedValue({ ...stored, professional_id: 8 }); // the admin linked it meanwhile

        renderApp("/agenda");

        expect(await screen.findByText("agenda page")).toBeTruthy();
    });
});
