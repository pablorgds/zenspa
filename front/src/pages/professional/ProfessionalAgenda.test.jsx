import { render, screen, fireEvent, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import ProfessionalAgenda from "./ProfessionalAgenda";

vi.mock("../../services/api", () => ({
    api: {
        professionalGetAgenda: vi.fn(),
        professionalUpdateBooking: vi.fn(),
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

describe("professional_agenda_actions", () => {
    const row = (id, status, name) => ({ id, time: "09:00", status, client_name: name, client_email: `${name}@example.com`, service_name: "Massagem" });

    function withBookings(...bookings) {
        api.professionalGetAgenda.mockResolvedValue(day({ bookings }));
    }

    function rowOf(name) {
        return screen.getByText(name).closest(".card");
    }

    it("offers_concluir_only_on_confirmed_and_cancelar_on_pending_or_confirmed", async () => {
        withBookings(row(1, "pendente", "Pia"), row(2, "confirmado", "Cora"), row(3, "concluído", "Dani"), row(4, "cancelado", "Eli"));

        render(<ProfessionalAgenda />);
        await screen.findByText("Pia");

        const buttons = (name) => within(rowOf(name)).queryAllByRole("button").map((button) => button.textContent);
        expect(buttons("Pia")).toEqual(["Cancelar"]);
        expect(buttons("Cora")).toEqual(["Concluir", "Cancelar"]);
        expect(buttons("Dani")).toEqual([]);
        expect(buttons("Eli")).toEqual([]);
    });

    it("concluir_shows_the_new_status_on_that_row", async () => {
        withBookings(row(2, "confirmado", "Cora"));
        api.professionalUpdateBooking.mockResolvedValue({ id: 2, status: "concluído" });
        const user = userEvent.setup();
        render(<ProfessionalAgenda />);
        await screen.findByText("Cora");

        await user.click(screen.getByRole("button", { name: "Concluir" }));

        expect(api.professionalUpdateBooking).toHaveBeenCalledWith(2, "concluído");
        expect(await within(rowOf("Cora")).findByText("concluído")).toBeTruthy();
        expect(within(rowOf("Cora")).queryAllByRole("button")).toHaveLength(0);
    });

    it("cancelar_asks_to_confirm_and_does_nothing_when_declined", async () => {
        withBookings(row(1, "pendente", "Pia"));
        vi.spyOn(window, "confirm").mockReturnValue(false);
        const user = userEvent.setup();
        render(<ProfessionalAgenda />);
        await screen.findByText("Pia");

        await user.click(screen.getByRole("button", { name: "Cancelar" }));

        expect(window.confirm).toHaveBeenCalled();
        expect(api.professionalUpdateBooking).not.toHaveBeenCalled();
        within(rowOf("Pia")).getByText("pendente");
    });

    it("cancelar_shows_cancelado_on_the_row_once_confirmed", async () => {
        withBookings(row(1, "pendente", "Pia"));
        vi.spyOn(window, "confirm").mockReturnValue(true);
        api.professionalUpdateBooking.mockResolvedValue({ id: 1, status: "cancelado" });
        const user = userEvent.setup();
        render(<ProfessionalAgenda />);
        await screen.findByText("Pia");

        await user.click(screen.getByRole("button", { name: "Cancelar" }));

        expect(api.professionalUpdateBooking).toHaveBeenCalledWith(1, "cancelado");
        expect(await within(rowOf("Pia")).findByText("cancelado")).toBeTruthy();
    });

    it("a_422_shows_the_api_message_and_keeps_the_row_unchanged", async () => {
        withBookings(row(2, "confirmado", "Cora"));
        api.professionalUpdateBooking.mockRejectedValue({ message: "Só é possível concluir um agendamento confirmado." });
        const user = userEvent.setup();
        render(<ProfessionalAgenda />);
        await screen.findByText("Cora");

        await user.click(screen.getByRole("button", { name: "Concluir" }));

        expect(await screen.findByRole("alert")).toHaveTextContent("Só é possível concluir um agendamento confirmado.");
        within(rowOf("Cora")).getByText("confirmado");
        expect(within(rowOf("Cora")).getAllByRole("button")).toHaveLength(2);
    });
});

