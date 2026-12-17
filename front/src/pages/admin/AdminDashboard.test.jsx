import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router-dom";
import { describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import AdminDashboard from "./AdminDashboard";

vi.mock("../../services/api", () => ({
    api: {
        getServices: vi.fn(),
        getProfessionals: vi.fn(),
        adminGetProfessionals: vi.fn(),
        adminCreateProfessional: vi.fn(),
        adminUpdateProfessional: vi.fn(),
        adminGetBookings: vi.fn(),
        adminUpdateBooking: vi.fn(),
    },
}));

const booking = {
    id: 7,
    professional_id: 1,
    date: "2026-10-05",
    time: "09:00",
    status: "pendente",
    service: { name: "Massagem" },
    user: { name: "Cliente" },
    professional: { name: "Ana" },
};

describe("admin_modal_stays_open_on_422", () => {
    it("admin_modal_stays_open_on_422", async () => {
        api.getServices.mockResolvedValue([]);
        api.adminGetProfessionals.mockResolvedValue([{ id: 1, name: "Ana" }]);
        api.adminGetBookings.mockResolvedValue([booking]);
        api.adminUpdateBooking.mockRejectedValue({ message: "Horário já reservado." });
        const user = userEvent.setup();

        render(
            <MemoryRouter>
                <AdminDashboard />
            </MemoryRouter>,
        );

        await user.click(await screen.findByRole("button", { name: "Agendamentos" }));
        await user.click(await screen.findByRole("button", { name: "Gerenciar" }));
        expect(await screen.findByRole("heading", { name: "Gerenciar Agendamento" })).toBeInTheDocument();

        await user.click(screen.getByRole("button", { name: "Salvar Alterações" }));

        expect(await screen.findByRole("alert")).toHaveTextContent("Horário já reservado.");
        expect(screen.getByRole("heading", { name: "Gerenciar Agendamento" })).toBeInTheDocument();
    });
});

describe("professional_link_field", () => {
    const linked = { id: 1, name: "Ana", role: "Massoterapeuta", rating: 5, specialties: ["Massagem"], user: { id: 9, name: "Ana U", email: "ana@example.com" } };

    async function openEdit(user) {
        api.getServices.mockResolvedValue([]);
        api.adminGetProfessionals.mockResolvedValue([linked]);
        render(
            <MemoryRouter>
                <AdminDashboard />
            </MemoryRouter>,
        );
        await user.click(await screen.findByRole("button", { name: "Profissionais" }));
        await user.click(await screen.findByRole("button", { name: "Editar" }));
        return screen.findByLabelText("E-mail do usuário");
    }

    it("shows_the_saved_email_and_sends_it_back_unchanged", async () => {
        api.adminUpdateProfessional.mockResolvedValue({ ...linked });
        const user = userEvent.setup();
        const field = await openEdit(user);

        expect(field).toHaveValue("ana@example.com");
        await user.click(screen.getByRole("button", { name: "Salvar" }));

        expect(api.adminUpdateProfessional).toHaveBeenCalledWith(1, expect.objectContaining({ user_email: "ana@example.com" }));
    });

    it("clears_the_link_when_the_field_is_emptied", async () => {
        api.adminUpdateProfessional.mockResolvedValue({ ...linked, user: null });
        const user = userEvent.setup();
        const field = await openEdit(user);

        await user.clear(field);
        await user.click(screen.getByRole("button", { name: "Salvar" }));

        expect(api.adminUpdateProfessional).toHaveBeenCalledWith(1, expect.objectContaining({ user_email: "" }));
    });

    it("keeps_the_modal_open_and_shows_the_422_message", async () => {
        api.adminUpdateProfessional.mockRejectedValue({ message: "Este usuário já está ligado a outro profissional." });
        const user = userEvent.setup();
        await openEdit(user);

        await user.click(screen.getByRole("button", { name: "Salvar" }));

        expect(await screen.findByRole("alert")).toHaveTextContent("Este usuário já está ligado a outro profissional.");
        expect(screen.getByLabelText("E-mail do usuário")).toBeInTheDocument();
    });
});

