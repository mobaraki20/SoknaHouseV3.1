"""QA-only assertions for the existing C81 native cash settlement case.
No production code or mock result can authorize installation.
"""
from collections import Counter

def full_cash_checks(before, after, response, request):
    total=int(request['expected_remaining_total']); sid=int(request['session_id'])
    records=after['settlements']; lines=after['settlement_lines']; tenders=after['settlement_tenders']; session=after['session']; rid=int(response['settlement_id'])
    record=records[0] if len(records)==1 else {}
    actual_items=Counter((int(x['id']),int(x['order_id']),int(x['quantity'])) for x in before['items'])
    paid_items=Counter((int(x['order_item_id']),int(x['order_id']),int(x['quantity'])) for x in lines)
    return {
      'settlement_count_and_identity': before['settlement_count']==0 and after['settlement_count']==1 and len(records)==1 and int(record.get('id',0))==rid and int(record.get('session_id',0))==sid and record.get('request_id')==request['request_id'] and bool(record.get('invoice_number')) and record.get('invoice_number')==response['invoice_number'],
      'settlement_record_contract': record.get('status')=='completed' and record.get('destination')=='direct' and record.get('settlement_kind')=='full' and record.get('tender_capture_status')=='recorded' and int(record.get('closes_session',0))==1,
      'settlement_record_amount': total>0 and int(record.get('total',-1))==total==int(response['total_amount']) and int(record.get('remaining_total',-1))==0==int(response['remaining_total']),
      'settlement_line_identity_and_quantity': bool(actual_items) and actual_items==paid_items and all(int(x['settlement_id'])==rid for x in lines),
      'settlement_line_money': bool(lines) and sum(int(x['final_amount']) for x in lines)==total and sum(int(x['gross_amount']) for x in lines)==int(record.get('subtotal',-1)) and sum(int(x['discount_amount']) for x in lines)==int(record.get('discount',-1)) and sum(int(x['tax_amount']) for x in lines)==int(record.get('tax_amount',-1)),
      'settlement_tender_money': len(tenders)==1 and int(tenders[0]['settlement_id'])==rid and tenders[0]['tender_type']=='cash' and int(tenders[0]['amount'])==total and response['tenders']==[{'type':'cash','amount':total}],
      'settlement_closed_account_contract': after['account'] is None and after['account_state']=='closed_session_409' and before['account_state']=='open' and int(before['account']['remaining_total'])==total,
      'settlement_session_and_orders_closed': int(session['id'])==sid and session['status']=='closed' and session['live_table_guard'] is None and int(session['checkout_total'])==total and session['settlement_destination']=='direct' and bool(after['orders']) and all(x['status']=='completed' for x in after['orders']),
      'settlement_no_order_or_receipt_duplicate': before['items']==after['items'] and before['receipts']==after['receipts'] and [x['id'] for x in before['orders']]==[x['id'] for x in after['orders']],
      'settlement_first_response_not_replay': response['idempotent'] is False,
    }

def replay_checks(after, replayed_db, first, replayed_response):
    keys=('settlement_id','invoice_number','session_id','destination','settlement_kind','tenders','total_amount','remaining_total')
    return {'settlement_replay_same_result': all(first[k]==replayed_response[k] for k in keys) and replayed_response['idempotent'] is True,
            'settlement_replay_no_financial_or_order_mutation': after==replayed_db}
