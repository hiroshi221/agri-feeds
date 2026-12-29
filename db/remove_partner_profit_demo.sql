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
DELETE FROM profit_subscriptions WHERE demo_id = @profit_demo_id;
DELETE FROM profit_advertisements WHERE demo_id = @profit_demo_id;
DELETE FROM profit_expenses WHERE demo_id = @profit_demo_id;
DELETE FROM profit_revenue_entries WHERE demo_id = @profit_demo_id;
DELETE FROM profit_periods WHERE demo_id = @profit_demo_id;
DELETE FROM profit_partners WHERE demo_id = @profit_demo_id;

COMMIT;
