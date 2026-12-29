START TRANSACTION;

SET @profit_demo_id = 'feasibility-study-year1';

DELETE vote
FROM profit_distribution_votes vote
INNER JOIN profit_distributions distribution ON distribution.distribution_id = vote.distribution_id
INNER JOIN profit_periods period ON period.period_id = distribution.period_id
WHERE period.demo_id = @profit_demo_id;

DELETE FROM profit_withdrawals WHERE demo_id = @profit_demo_id;
DELETE FROM profit_distributions
WHERE period_id IN (SELECT period_id FROM profit_periods WHERE demo_id = @profit_demo_id);
-- Remove legacy demo subscription rows; the study forecast remains a single unsplit amount.
DELETE FROM profit_subscriptions WHERE demo_id = @profit_demo_id;
DELETE FROM profit_advertisements WHERE demo_id = @profit_demo_id;
DELETE FROM profit_expenses WHERE demo_id = @profit_demo_id;
DELETE FROM profit_revenue_entries WHERE demo_id = @profit_demo_id;
DELETE FROM profit_periods WHERE demo_id = @profit_demo_id;
DELETE FROM profit_partners WHERE demo_id = @profit_demo_id;

INSERT INTO profit_partners (name, role, share_percent, capital_contribution, demo_id) VALUES
    ('Demo Partner 1', 'partner', 25.00, 750000.00, @profit_demo_id),
    ('Demo Partner 2', 'partner', 25.00, 750000.00, @profit_demo_id),
    ('Demo Partner 3', 'partner', 25.00, 750000.00, @profit_demo_id),
    ('Demo Partner 4', 'partner', 25.00, 750000.00, @profit_demo_id);

INSERT INTO profit_revenue_entries (period_month, source, amount, description, demo_id) VALUES
    ('2026-01-01', 'demo_revenue', 150000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-02-01', 'demo_revenue', 165000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-03-01', 'demo_revenue', 180000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-04-01', 'demo_revenue', 198000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-05-01', 'demo_revenue', 218000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-06-01', 'demo_revenue', 240000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-07-01', 'demo_revenue', 264000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-08-01', 'demo_revenue', 290000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-09-01', 'demo_revenue', 319000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-10-01', 'demo_revenue', 351000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-11-01', 'demo_revenue', 386000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id),
    ('2026-12-01', 'demo_revenue', 425000.00, 'Demo data (feasibility study) - Year 1 forecast', @profit_demo_id);

CREATE TEMPORARY TABLE profit_demo_months (month_num TINYINT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO profit_demo_months (month_num) VALUES (1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11),(12);

CREATE TEMPORARY TABLE profit_demo_expense_categories (
    category VARCHAR(120) NOT NULL,
    annual_amount DECIMAL(12,2) NOT NULL
);
INSERT INTO profit_demo_expense_categories (category, annual_amount) VALUES
    ('Salaries, 13th month pay and benefits', 1188000.00),
    ('Rent', 60000.00),
    ('Utilities', 90400.00),
    ('Licenses and permits', 5000.00),
    ('Office supplies and cleaning', 5285.00),
    ('Website hosting and maintenance', 10000.00),
    ('Depreciation, office equipment', 27200.00),
    ('Depreciation, delivery equipment and vehicles', 72900.00),
    ('Amortization, website and system', 38333.33);

INSERT INTO profit_expenses (period_month, category, amount, description, demo_id)
SELECT
    STR_TO_DATE(CONCAT('2026-', LPAD(months.month_num, 2, '0'), '-01'), '%Y-%m-%d'),
    categories.category,
    CASE
        WHEN months.month_num = 12 THEN categories.annual_amount
            - (FLOOR(categories.annual_amount * 100 / 12) * 11 / 100)
        ELSE FLOOR(categories.annual_amount * 100 / 12) / 100
    END,
    'Even allocation of annual figure',
    @profit_demo_id
FROM profit_demo_months months
CROSS JOIN profit_demo_expense_categories categories;

INSERT INTO profit_periods (period_month, data_mode, status, demo_id)
SELECT STR_TO_DATE(CONCAT('2026-', LPAD(month_num, 2, '0'), '-01'), '%Y-%m-%d'), 'demo', 'draft', @profit_demo_id
FROM profit_demo_months;

DROP TEMPORARY TABLE profit_demo_expense_categories;
DROP TEMPORARY TABLE profit_demo_months;

COMMIT;
