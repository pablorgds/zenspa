import { afterEach, describe, expect, it, vi } from "vitest";
import { api } from "./api";

afterEach(() => {
    vi.unstubAllGlobals();
});

describe("api_cancel_booking", () => {
    it("throws_the_message_the_api_sent_on_a_422", async () => {
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({
            ok: false,
            status: 422,
            json: async () => ({ message: "Cancelamento só é permitido com pelo menos 24 horas de antecedência." }),
        }));

        await expect(api.cancelBooking(7)).rejects.toThrow("Cancelamento só é permitido com pelo menos 24 horas de antecedência.");
    });

    it("falls_back_to_the_generic_text_when_the_body_is_not_json", async () => {
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({
            ok: false,
            status: 500,
            json: async () => {
                throw new Error("not json");
            },
        }));

        await expect(api.cancelBooking(7)).rejects.toThrow("Não foi possível cancelar o agendamento.");
    });

    it("returns_the_booking_on_success", async () => {
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, status: 200, json: async () => ({ id: 7, status: "cancelado" }) }));

        await expect(api.cancelBooking(7)).resolves.toEqual({ id: 7, status: "cancelado" });
    });
});
