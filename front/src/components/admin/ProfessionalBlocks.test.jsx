import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import ProfessionalBlocks from "./ProfessionalBlocks";

vi.mock("../../services/api", () => ({
    api: {
        adminGetBlocks: vi.fn(),
        adminCreateBlock: vi.fn(),
        adminDeleteBlock: vi.fn(),
    },
}));

const existing = { id: 1, starts_at: "2026-10-05 13:00", ends_at: "2026-10-05 15:00", reason: "Consulta" };

function fill(start, end, reason) {
    fireEvent.change(screen.getByLabelText("Início do bloqueio"), { target: { value: start } });
    fireEvent.change(screen.getByLabelText("Fim do bloqueio"), { target: { value: end } });
    if (reason) fireEvent.change(screen.getByLabelText("Motivo do bloqueio"), { target: { value: reason } });
}

beforeEach(() => {
    vi.clearAllMocks();
    api.adminGetBlocks.mockResolvedValue([existing]);
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe("professional_blocks_panel", () => {
    it("lists_the_blocks_of_the_professional", async () => {
        render(<ProfessionalBlocks professionalId={3} />);

        expect(await screen.findByText("Consulta")).toBeTruthy();
        expect(api.adminGetBlocks).toHaveBeenCalledWith(3);
        expect(screen.getByText("2026-10-05 13:00")).toBeTruthy();
    });

    it("shows_the_empty_state", async () => {
        api.adminGetBlocks.mockResolvedValue([]);

        render(<ProfessionalBlocks professionalId={3} />);

        expect(await screen.findByText("Nenhum bloqueio cadastrado.")).toBeTruthy();
    });

    it("creates_with_space_separated_datetimes_and_lists_the_result", async () => {
        api.adminGetBlocks.mockResolvedValue([]);
        api.adminCreateBlock.mockResolvedValue({ id: 9, starts_at: "2026-12-24 00:00", ends_at: "2026-12-26 23:59", reason: "Recesso" });
        const user = userEvent.setup();
        render(<ProfessionalBlocks professionalId={3} />);
        await screen.findByText("Nenhum bloqueio cadastrado.");

        fill("2026-12-24T00:00", "2026-12-26T23:59", "Recesso");
        await user.click(screen.getByRole("button", { name: "Bloquear" }));

        await waitFor(() => expect(api.adminCreateBlock).toHaveBeenCalledWith(3, {
            starts_at: "2026-12-24 00:00",
            ends_at: "2026-12-26 23:59",
            reason: "Recesso",
        }));
        expect(await screen.findByText("Recesso")).toBeTruthy();
    });

    it("whole_day_fills_midnight_to_23_59_of_the_start_date", async () => {
        const user = userEvent.setup();
        render(<ProfessionalBlocks professionalId={3} />);
        await screen.findByText("Consulta");

        fireEvent.change(screen.getByLabelText("Início do bloqueio"), { target: { value: "2026-10-05T13:00" } });
        await user.click(screen.getByRole("button", { name: "Dia inteiro" }));

        expect(screen.getByLabelText("Início do bloqueio").value).toBe("2026-10-05T00:00");
        expect(screen.getByLabelText("Fim do bloqueio").value).toBe("2026-10-05T23:59");
    });

    it("shows_the_422_message_with_the_conflicting_booking_ids", async () => {
        api.adminCreateBlock.mockRejectedValue({ message: "Existem agendamentos ativos nesse intervalo.", booking_ids: [4, 8] });
        const user = userEvent.setup();
        render(<ProfessionalBlocks professionalId={3} />);
        await screen.findByText("Consulta");

        fill("2026-10-05T10:00", "2026-10-05T11:00");
        await user.click(screen.getByRole("button", { name: "Bloquear" }));

        expect(await screen.findByText(/Existem agendamentos ativos nesse intervalo\. \(agendamentos: 4, 8\)/)).toBeTruthy();
        expect(screen.getAllByRole("row")).toHaveLength(2);
    });

    it("deletes_after_confirming", async () => {
        vi.spyOn(window, "confirm").mockReturnValue(true);
        api.adminDeleteBlock.mockResolvedValue(true);
        const user = userEvent.setup();
        render(<ProfessionalBlocks professionalId={3} />);
        await screen.findByText("Consulta");

        await user.click(screen.getByRole("button", { name: "Excluir" }));

        await waitFor(() => expect(api.adminDeleteBlock).toHaveBeenCalledWith(3, 1));
        expect(await screen.findByText("Nenhum bloqueio cadastrado.")).toBeTruthy();
    });

    it("keeps_the_block_when_the_delete_is_not_confirmed", async () => {
        vi.spyOn(window, "confirm").mockReturnValue(false);
        const user = userEvent.setup();
        render(<ProfessionalBlocks professionalId={3} />);
        await screen.findByText("Consulta");

        await user.click(screen.getByRole("button", { name: "Excluir" }));

        expect(api.adminDeleteBlock).not.toHaveBeenCalled();
        expect(screen.getByText("Consulta")).toBeTruthy();
    });
});
