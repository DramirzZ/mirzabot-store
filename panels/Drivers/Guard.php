<?php

class GuardPanelDriver extends BasePanelDriver
{
    public function create(array $vars)
    {
        $usernameC = $vars['usernameC'];
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $data_limit = $vars['data_limit'];
        $expire = $vars['expire'];
        $Get_Data_Product = $vars['Get_Data_Product'];
        $note = $vars['note'];
        $Output = $vars['Output'];
        $invoice = $vars['invoice'];
        $domainhosts = $vars['domainhosts'];

        $ConnectToPanel = adduser_guard(
            $Get_Data_Panel['name_panel'],
            $data_limit,
            $usernameC,
            $expire,
            $Get_Data_Product['name_product'],
            $note,
            (string) ($Get_Data_Product['code_product'] ?? '')
        );

        if (!empty($ConnectToPanel['error'])) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $ConnectToPanel['error'],
            ];
        }

        $decoded = json_decode($ConnectToPanel['body'] ?? '', true);
        if (!is_array($decoded)) {
            return $this->invalidPanelResponse($ConnectToPanel);
        }

        if (($ConnectToPanel['status'] ?? 500) >= 400) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $decoded['detail'] ?? $decoded['message'] ?? $decoded['error'] ?? ('error code : ' . $ConnectToPanel['status']),
            ];
        }

        $sub = isset($decoded[0]) && is_array($decoded[0]) ? $decoded[0] : $decoded;
        if (empty($sub['username'])) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $decoded['detail'] ?? $decoded['message'] ?? 'Guard panel did not return subscription username',
            ];
        }

        $rawSubUrl = (string) ($sub['subscription_link'] ?? '');
        if ($rawSubUrl !== '') {
            $rawSubUrl = absoluteSubscriptionUrl($rawSubUrl, $Get_Data_Panel['url_panel']);
        }

        $Output['status'] = 'successful';
        $Output['username'] = $sub['username'];
        $Output['subscription_url'] = $invoice != false
            ? "https://$domainhosts/sub/" . $invoice['id_invoice']
            : $rawSubUrl;
        $Output['configs'] = links_guard($Get_Data_Panel['name_panel'], $sub['username'], $rawSubUrl);
        return $Output;
    }

    public function read(array $vars)
    {
        $username = $vars['username'];
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $invoice = $vars['invoice'];
        $domainhosts = $vars['domainhosts'];

        $UsernameData = getuser_guard($username, $Get_Data_Panel['name_panel']);
        if (!empty($UsernameData['error'])) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $UsernameData['error'],
            ];
        }
        if (($UsernameData['status'] ?? 500) >= 400 || empty($UsernameData['user'])) {
            $err = json_decode($UsernameData['body'] ?? '', true);
            return [
                'status' => 'Unsuccessful',
                'msg' => $err['detail'] ?? $err['message'] ?? ('error code : ' . ($UsernameData['status'] ?? '?')),
            ];
        }

        $sub = $UsernameData['user'];
        $rawSubUrl = (string) ($sub['subscription_link'] ?? '');
        if ($rawSubUrl !== '') {
            $rawSubUrl = absoluteSubscriptionUrl($rawSubUrl, $Get_Data_Panel['url_panel']);
        }

        $expireTs = 0;
        if (!empty($sub['expired_at'])) {
            $parsed = strtotime((string) $sub['expired_at']);
            if ($parsed !== false) {
                $expireTs = $parsed;
            }
        } elseif (!empty($sub['limit_expire']) && (int) $sub['limit_expire'] > 0) {
            $expireTs = (int) $sub['limit_expire'];
        }

        $onlineAt = null;
        if (!empty($sub['last_online_at'])) {
            $lastOnlineTs = strtotime((string) $sub['last_online_at']);
            if ($lastOnlineTs !== false && $lastOnlineTs > time() - 90) {
                $onlineAt = 'online';
            } else {
                $onlineAt = (string) $sub['last_online_at'];
            }
        }

        return [
            'status' => status_guard($sub),
            'username' => $sub['username'],
            'data_limit' => (int) ($sub['limit_usage'] ?? 0),
            'expire' => $expireTs,
            'online_at' => $onlineAt,
            'used_traffic' => used_traffic_guard($sub),
            'lifetime_used_traffic' => (int) ($sub['total_usage'] ?? 0),
            'links' => links_guard($Get_Data_Panel['name_panel'], $sub['username'], $rawSubUrl),
            'subscription_url' => $invoice != false
                ? "https://$domainhosts/sub/" . $invoice['id_invoice']
                : $rawSubUrl,
            'sub_updated_at' => $sub['last_request_at'] ?? null,
            'sub_last_user_agent' => $sub['last_client_agent'] ?? null,
            'uuid' => $sub['access_key'] ?? null,
            'data_limit_reset' => 'no_reset',
        ];
    }

    public function revokeSub(array $vars)
    {
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];

        $revoke = revoke_sub_guard($username, $name_panel);
        if (!empty($revoke['error'])) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $revoke['error'],
            ];
        }
        if (($revoke['status'] ?? 500) >= 400) {
            $err = json_decode($revoke['body'] ?? '', true);
            return [
                'status' => 'Unsuccessful',
                'msg' => $err['detail'] ?? $err['message'] ?? ('error code : ' . $revoke['status']),
            ];
        }

        $Data_User = $this->DataUser($name_panel, $username);
        return [
            'status' => 'successful',
            'configs' => $Data_User['links'] ?? [],
            'subscription_url' => $Data_User['subscription_url'] ?? '',
        ];
    }

    public function remove(array $vars)
    {
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $username = $vars['username'];

        $res = removeuser_guard($Get_Data_Panel['name_panel'], $username);
        if (!empty($res['error'])) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $res['error'],
            ];
        }
        if (($res['status'] ?? 500) >= 400) {
            $err = json_decode($res['body'] ?? '', true);
            return [
                'status' => 'Unsuccessful',
                'msg' => $err['detail'] ?? $err['message'] ?? ('error code : ' . $res['status']),
            ];
        }

        return [
            'status' => 'successful',
            'username' => $username,
        ];
    }

    public function modify(array $vars)
    {
        $name_panel = $vars['name_panel'];
        $username = $vars['username'];
        $config = $vars['config'];

        $modify = Modifyuser_guard($name_panel, $username, $config);
        if (!empty($modify['error'])) {
            return [
                'status' => false,
                'msg' => $modify['error'],
            ];
        }
        if (($modify['status'] ?? 500) >= 400) {
            $err = json_decode($modify['body'] ?? '', true);
            return [
                'status' => false,
                'msg' => $err['detail'] ?? $err['message'] ?? ('error code : ' . $modify['status']),
            ];
        }

        return [
            'status' => true,
            'data' => json_decode($modify['body'] ?? '', true),
        ];
    }

    public function changeStatus(array $vars)
    {
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];
        $DataUserOut = $vars['DataUserOut'];

        if (($DataUserOut['status'] ?? '') === 'active') {
            $res = disableduser_guard($name_panel, $username);
        } else {
            $res = enableuser_guard($name_panel, $username);
        }

        if (!empty($res['error'])) {
            return [
                'status' => 'Unsuccessful',
                'msg' => $res['error'],
            ];
        }
        if (($res['status'] ?? 500) >= 400) {
            $err = json_decode($res['body'] ?? '', true);
            return [
                'status' => 'Unsuccessful',
                'msg' => $err['detail'] ?? $err['message'] ?? ('error code : ' . ($res['status'] ?? '?')),
            ];
        }

        return [
            'status' => 'successful',
            'msg' => null,
        ];
    }

    public function resetUsage(array $vars)
    {
        $username = $vars['username'];
        $panel = $vars['panel'];

        $reset = ResetUserDataUsage_guard($username, $panel['name_panel']);
        if (!empty($reset['error'])) {
            return [
                'status' => false,
                'msg' => 'error : ' . $reset['error'],
            ];
        }
        if (($reset['status'] ?? 500) >= 400) {
            $err = json_decode($reset['body'] ?? '', true);
            return [
                'status' => false,
                'msg' => $err['detail'] ?? $err['message'] ?? ('error code : ' . $reset['status']),
            ];
        }

        return [
            'status' => true,
            'msg' => 'successful',
        ];
    }

    public function extendService(array $vars)
    {
        $data_limit_new = (int) $vars['data_limit_new'];
        $time_new = (int) $vars['time_new'];
        $username = $vars['username'];
        $panel = $vars['panel'];

        $data = [
            'enabled' => true,
            'limit_usage' => $data_limit_new,
            'limit_expire' => $time_new,
        ];
        return $this->applyModify($username, $panel['name_panel'], $data);
    }

    public function extraVolume(array $vars)
    {
        $new_limit = (int) $vars['new_limit'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];

        return $this->applyModify($username_account, $panel['name_panel'], [
            'limit_usage' => $new_limit,
        ]);
    }

    public function extraTime(array $vars)
    {
        $new_limit = (int) $vars['new_limit'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];

        return $this->applyModify($username_account, $panel['name_panel'], [
            'limit_expire' => $new_limit,
        ]);
    }
}
