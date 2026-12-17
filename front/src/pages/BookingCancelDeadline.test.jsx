import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../services/api";
import BookingDetailsPage from "./BookingDetailsPage";
import MyBookingsPage from "./MyBookingsPage";

vi.mock("../services/api", () => ({
    api: {
        getBookings: vi.fn(),
        getBooking: vi.fn(),
        cancelBooking: vi.fn(),
    },
}));

const DEADLINE_MESSAGE = "Cancelamento só é permitido com pelo menos 24 horas de antecedência.";

const booking = {
    id: 7,
    status: "pendente",
    service: { name: "Massagem" },
    professional: { name: "Ana" },
    professionalName: "Ana",
    date: "2026-10-05",
    time: "09:00",
    price: 160,
    location: "ZenSpa",
};

beforeEach(() => {
    vi.clearAllMocks();
    vi.spyOn(window, "confirm").mockReturnValue(true);
    api.getBookings.mockResolvedValue([booking]);
    api.getBooking.mockResolvedValue({ ...booking, service: "Massagem" });
    api.cancelBooking.mockRejectedValue(new Error(DEADLINE_MESSAGE));
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe("client_cancel_deadline_message", () => {
    it("my_bookings_shows_the_api_message_and_keeps_the_booking", async () => {
        const user = userEvent.setup();
        render(<MemoryRouter><MyBookingsPage /></MemoryRouter>);

        await user.click(await screen.findByRole("button", { name: "Cancelar" }));

        expect(await screen.findByText(DEADLINE_MESSAGE)).toBeTruthy();
        expect(screen.queryByText(/Não foi possível cancelar o agendamento/)).toBeNull();
        expect(screen.getByText("Pendente")).toBeTruthy();
    });

    it("booking_details_shows_the_api_message_and_keeps_the_status", async () => {
        const user = userEvent.setup();
        render(
            <MemoryRouter initialEntries={["/meus-agendamentos/7"]}>
                <Routes>
                    <Route path="/meus-agendamentos/:id" element={<BookingDetailsPage />} />
                </Routes>
            </MemoryRouter>,
        );

        await user.click(await screen.findByRole("button", { name: "Cancelar" }));

        expect(await screen.findByText(DEADLINE_MESSAGE)).toBeTruthy();
        expect(screen.queryByText(/Não foi possível cancelar o agendamento/)).toBeNull();
        expect(screen.getByText("Pendente")).toBeTruthy();
    });

    it("my_bookings_falls_back_to_the_generic_text_for_an_error_without_message", async () => {
        api.cancelBooking.mockRejectedValue(new Error(""));
        const user = userEvent.setup();
        render(<MemoryRouter><MyBookingsPage /></MemoryRouter>);

        await user.click(await screen.findByRole("button", { name: "Cancelar" }));

        await waitFor(() => expect(screen.getByText(/Não foi possível cancelar o agendamento/)).toBeTruthy());
    });
});
