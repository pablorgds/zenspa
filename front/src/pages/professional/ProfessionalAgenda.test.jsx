import { render, screen, fireEvent, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import ProfessionalAgenda from "./ProfessionalAgenda";

vi.mock("../../services/api", () => ({
    api: {
        professionalGetAgenda: vi.fn(),
    },
}));

function day(overrides = {}) {
    return {
        date: "2026-10-05",
        professional: { id: 3, name: "Ana" },
        bookings: [],
        blocks: [],
        ...overrides,
    };
}

afterEach(() => {
    vi.useRealTimers();
});

beforeEach(() => {
    vi.clearAllMocks();
    api.professionalGetAgenda.mockResolvedValue(day());
});

describe("professional_agenda_page", () => {
    it("shows_loading_then_the_professional_name", async () => {
        render(<ProfessionalAgenda />);

        expect(screen.getByText("Carregando agenda...")).toBeTruthy();
        expect(await screen.findByRole("heading", { name: "Minha agenda - Ana" })).toBeTruthy();
    });

    it("shows_the_empty_day_text", async () => {
        render(<ProfessionalAgenda />);

        expect(await screen.findByText("Nenhum agendamento neste dia.")).toBeTruthy();
    });

    it("lists_each_booking_with_time_status_service_and_client", async () => {
        api.professionalGetAgenda.mockResolvedValue(day({
            bookings: [
                { id: 1, time: "09:00", status: "concluído", client_name: "Davi", client_email: "davi@example.com", service_name: "Massagem" },
                { id: 2, time: "11:00", status: "pendente", client_name: "Carla", client_email: "carla@example.com", service_name: "Drenagem" },
            ],
        }));

        render(<ProfessionalAgenda />);

        expect(await screen.findByText("Davi")).toBeTruthy();
        for (const text of ["09:00", "concluído", "Massagem", "davi@example.com", "11:00", "pendente", "Drenagem", "Carla", "carla@example.com"]) {
            expect(screen.getByText(text)).toBeTruthy();
        }
        expect(screen.queryByText("Nenhum agendamento neste dia.")).toBeNull();
    });

    it("shows_the_blocks_of_the_day_with_their_reason", async () => {
        api.professionalGetAgenda.mockResolvedValue(day({
            blocks: [{ id: 5, starts_at: "2026-10-05 13:00", ends_at: "2026-10-05 15:00", reason: "Consulta" }],
        }));

        render(<ProfessionalAgenda />);

        const block = await screen.findByText(/Bloqueio/);
        expect(block.textContent).toContain("13:00");
        expect(block.textContent).toContain("Consulta");
        expect(screen.queryByText("Nenhum agendamento neste dia.")).toBeNull();
    });

    it("shows_the_api_error", async () => {
        api.professionalGetAgenda.mockRejectedValue({ message: "Acesso restrito a profissionais." });

        render(<ProfessionalAgenda />);

        expect(await screen.findByRole("alert")).toHaveTextContent("Acesso restrito a profissionais.");
    });

    it("defaults_to_the_local_day_and_refetches_when_the_date_changes", async () => {
        vi.useFakeTimers({ toFake: ["Date"] });
        vi.setSystemTime(new Date(2026, 9, 5, 10, 0, 0));

        render(<ProfessionalAgenda />);

        await waitFor(() => expect(api.professionalGetAgenda).toHaveBeenCalledWith("2026-10-05"));
        expect(screen.getByLabelText("Data").value).toBe("2026-10-05");

        fireEvent.change(screen.getByLabelText("Data"), { target: { value: "2026-10-06" } });

        await waitFor(() => expect(api.professionalGetAgenda).toHaveBeenCalledWith("2026-10-06"));
    });
});
