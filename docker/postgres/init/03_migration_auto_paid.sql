-- ================================================================
-- Migration: Auto-set is_fully_paid when order becomes 'Выполнен' or 'Забронирован'
-- Date: 2025-05-30
-- ================================================================

-- 1. Update the trigger function
CREATE OR REPLACE FUNCTION check_order_payment_status() RETURNS TRIGGER AS $$
BEGIN
    -- Менять статус на «Забронирован» только при реальном изменении предоплаты,
    -- а не при обновлении total_cost (seed-скрипты, пересчёт состава).
    IF NEW.prepayment_amount > 0
       AND (TG_OP = 'INSERT' OR (OLD.prepayment_amount IS DISTINCT FROM NEW.prepayment_amount AND OLD.status = 'В обработке'))
    THEN
        NEW.status := 'Забронирован';
    END IF;

    -- При переходе в «Выполнен» или «Забронирован» автоматически отмечать заказ как оплаченный
    IF NEW.status IN ('Выполнен', 'Забронирован') THEN
        NEW.is_fully_paid := TRUE;
    ELSE
        NEW.is_fully_paid := (NEW.prepayment_amount >= NEW.total_cost AND NEW.total_cost > 0);
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- 2. Drop the old trigger and recreate with status column included
DROP TRIGGER IF EXISTS trg_payment_status ON Orders;
CREATE TRIGGER trg_payment_status BEFORE INSERT OR UPDATE OF prepayment_amount, total_cost, status ON Orders
FOR EACH ROW EXECUTE FUNCTION check_order_payment_status();

-- 3. Backfill existing orders that are already 'Выполнен' or 'Забронирован' but not marked as paid
UPDATE Orders SET is_fully_paid = TRUE WHERE status IN ('Выполнен', 'Забронирован') AND is_fully_paid = FALSE;
