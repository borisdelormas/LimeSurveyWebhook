<?php

/***** ***** ***** ***** *****
* Send a curl post request after each afterSurveyComplete event
* Also supports SFTP file deposit of responses
*
* @originalauthor Stefan Verweij <stefan@evently.nl>
* @copyright 2016 Evently <https://www.evently.nl>
  @author IrishWolf
* @copyright 2023 Nerds Go Casual e.V.
* @license GPL v3
* @version 1.1.0
*
* This program is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
***** ***** ***** ***** *****/

class LimeSurveyWebhook extends PluginBase
    {
        protected $storage = 'DbStorage';
        static protected $description = 'A simple Webhook for LimeSurvey with SFTP support';
        static protected $name = 'LimeSurveyWebhook';
        protected $surveyId;

        public function init()
            {
                $this->subscribe('afterSurveyComplete');
            }

        protected $settings = array(
            'sUrl' => array(
                'type' => 'string',
                'label' => 'The default URL to send the webhook to:',
                'help' => 'To test get one from https://webhook.site'
            ),
            'sId' => array(
                'type' => 'string',
                'default' => '000000',
                'label' => 'The ID of the surveys:',
                'help' => 'The unique number of the surveys. You can set multiple surveys with an "," as separator. Example: 123456, 234567, 345678'
            ),
            'sAuthToken' => array(
                'type' => 'string',
                'label' => 'API Authentication Token',
                'help' => 'Maybe you need a token to verify your request? <br> This will be send in plain text / not encoded!'
            ),
            'sBug' => array(
                'type' => 'select',
                'options' => array(
                    0 => 'No',
                    1 => 'Yes'
                ),
                'default' => 0,
                'label' => 'Enable Debug Mode',
                'help' => 'Enable debugmode to see what data is transmitted. Respondents will see this as well so you should turn this off for live surveys'
            ),
            // SFTP settings
            'sSftpEnabled' => array(
                'type' => 'select',
                'options' => array(
                    0 => 'No',
                    1 => 'Yes'
                ),
                'default' => 0,
                'label' => 'Enable SFTP file deposit',
                'help' => 'When enabled, each survey response will be saved as a .txt file and uploaded via SFTP. The file is placed in a subdirectory named after the survey ID.'
            ),
            'sSftpHost' => array(
                'type' => 'string',
                'label' => 'SFTP Host',
                'help' => 'Hostname or IP address of the SFTP server'
            ),
            'sSftpPort' => array(
                'type' => 'string',
                'default' => '22',
                'label' => 'SFTP Port',
                'help' => 'SFTP server port (default: 22)'
            ),
            'sSftpUser' => array(
                'type' => 'string',
                'label' => 'SFTP Username',
                'help' => 'Username for SFTP authentication'
            ),
            'sSftpPassword' => array(
                'type' => 'password',
                'label' => 'SFTP Password',
                'help' => 'Password for SFTP authentication'
            ),
            'sSftpBasePath' => array(
                'type' => 'string',
                'default' => '/uploads',
                'label' => 'SFTP Base Path',
                'help' => 'Remote base directory. A subdirectory named after the survey ID will be created inside it. Example: /uploads'
            ),
        );

        /***** ***** ***** ***** *****
        * Send the webhook on completion of a survey
        ***** ***** ***** ***** *****/
        public function afterSurveyComplete()
            {
                $oEvent = $this->getEvent();
                $surveyId = $oEvent->get('surveyId');
                $hookSurveyId = $this->get('sId', null, null, $this->settings['sId']['default']);
                $hookSurveyIdArray = explode(',', preg_replace('/\s+/', '', $hookSurveyId));

                if (in_array($surveyId, $hookSurveyIdArray))
                    {
                        if (!empty($this->get('sUrl', null, null, '')))
                            {
                                $this->callWebhook('afterSurveyComplete');
                            }

                        if ($this->get('sSftpEnabled', null, null, 0) == 1)
                            {
                                $this->sendViaSftp($surveyId);
                            }
                    }

                return;
            }

        /***** ***** ***** ***** *****
        * Calls a webhook
        ***** ***** ***** ***** *****/
        private function callWebhook($comment)
            {
                $time_start = microtime(true);
                $event = $this->getEvent();
                $surveyId = $event->get('surveyId');
                $responseId = $event->get('responseId');
                $response = $this->pluginManager->getAPI()->getResponse($surveyId, $responseId);
                $submitDate = $response['submitdate'];
                $url = $this->get('sUrl', null, null, '');
                $auth = $this->get('sAuthToken', null, null, '');
                $parameters = array(
                    "api_token" => $auth,
                    "survey" => $surveyId,
                    "event" => $comment,
                    "respondId" => $responseId,
                    "response" => $response,
                    "submitDate" => $submitDate,
                    "token" => isset($sToken) ? $sToken : null
                );
                $hookSent = $this->httpPost($url, $parameters);

                $this->log($comment . " | Params: " . json_encode($parameters) . json_encode($hookSent));
                $this->debug($url, $parameters, $hookSent, $time_start, $response);

                return;
            }

        /***** ***** ***** ***** *****
        * Build a plain-text representation of the response
        ***** ***** ***** ***** *****/
        private function buildTextContent($surveyId, $responseId, $response)
            {
                $lines = array();
                $lines[] = 'Survey ID   : ' . $surveyId;
                $lines[] = 'Response ID : ' . $responseId;
                $lines[] = 'Submit Date : ' . (isset($response['submitdate']) ? $response['submitdate'] : '');
                $lines[] = str_repeat('-', 60);

                foreach ($response as $key => $value)
                    {
                        if ($key === 'submitdate') continue;
                        $lines[] = $key . ' : ' . (is_array($value) ? json_encode($value) : $value);
                    }

                return implode("\n", $lines) . "\n";
            }

        /***** ***** ***** ***** *****
        * Upload response as .txt file via SFTP
        * Remote path: <basePath>/<surveyId>/<surveyId>_<responseId>_<timestamp>.txt
        ***** ***** ***** ***** *****/
        private function sendViaSftp($surveyId)
            {
                if (!function_exists('ssh2_connect'))
                    {
                        $this->log('SFTP error: PHP ssh2 extension is not available.');
                        return;
                    }

                $event      = $this->getEvent();
                $responseId = $event->get('responseId');
                $response   = $this->pluginManager->getAPI()->getResponse($surveyId, $responseId);

                $host     = $this->get('sSftpHost', null, null, '');
                $port     = (int) $this->get('sSftpPort', null, null, 22);
                $user     = $this->get('sSftpUser', null, null, '');
                $password = $this->get('sSftpPassword', null, null, '');
                $basePath = rtrim($this->get('sSftpBasePath', null, null, '/uploads'), '/');

                if (empty($host) || empty($user))
                    {
                        $this->log('SFTP error: host or user not configured.');
                        return;
                    }

                $connection = @ssh2_connect($host, $port);
                if ($connection === false)
                    {
                        $this->log('SFTP error: could not connect to ' . $host . ':' . $port);
                        return;
                    }

                if (!@ssh2_auth_password($connection, $user, $password))
                    {
                        $this->log('SFTP error: authentication failed for user ' . $user);
                        return;
                    }

                $sftp = @ssh2_sftp($connection);
                if ($sftp === false)
                    {
                        $this->log('SFTP error: could not initialise SFTP subsystem.');
                        return;
                    }

                $remoteDir = $basePath . '/' . $surveyId;

                // Create survey directory if it does not exist
                if (!@ssh2_sftp_stat($sftp, $remoteDir))
                    {
                        @ssh2_sftp_mkdir($sftp, $remoteDir, 0755, true);
                    }

                $filename   = $surveyId . '_' . $responseId . '_' . date('YmdHis') . '.txt';
                $remotePath = $remoteDir . '/' . $filename;
                $content    = $this->buildTextContent($surveyId, $responseId, $response);

                $stream = @fopen('ssh2.sftp://' . intval($sftp) . $remotePath, 'w');
                if ($stream === false)
                    {
                        $this->log('SFTP error: could not open remote file for writing: ' . $remotePath);
                        return;
                    }

                fwrite($stream, $content);
                fclose($stream);

                $this->log('SFTP: response ' . $responseId . ' deposited to ' . $host . $remotePath);

                if ($this->get('sBug', null, null, 0) == 1)
                    {
                        $html  = '<pre><br>----------------------------- SFTP DEBUG -----------------------------<br>';
                        $html .= 'File deposited: ' . $host . $remotePath . '<br>';
                        $html .= 'Content:<br>' . htmlspecialchars($content);
                        $html .= '</pre>';
                        $this->getEvent()->getContent($this)->addContent($html);
                    }

                return;
            }

        private function getLastResponse($surveyId, $additionalFields)
            {
                if ($additionalFields)
                    {
                        $columnsInDB = \getQuestionInformation\helpers\surveyCodeHelper::getAllQuestions($surveyId);

                        $aadditionalSQGA = array();
                        foreach ($additionalFields as $field)
                            {
                                $push_val = array_search(trim($field), $columnsInDB);
                                if ($push_val) array_push($aadditionalSQGA, $push_val);
                            }
                        if (count($additionalFields) > 0)
                            {
                            $sadditionalSQGA = ", " . implode(', ', $aadditionalSQGA);
                            }
                    }

                $responseTable = $this->api->getResponseTable($surveyId);
                $query = "SELECT id, token, submitdate {$sadditionalSQGA} FROM {$responseTable} ORDER BY submitdate DESC LIMIT 1";
                $rawResult = Yii::app()->db->createCommand($query)->queryRow();

                $result = $rawResult;

                if (count($aadditionalSQGA) > 0)
                    {
                        foreach ($aadditionalSQGA as $SQGA)
                            {
                                $result[$columnsInDB[$SQGA]] = htmlspecialchars($rawResult[$SQGA]);
                                if ($push_val)
                                    array_push($aadditionalSQGA, $push_val);
                            }
                    }

                return $result;
            }

        /***** ***** ***** ***** *****
        * httpPost function
        ***** ***** ***** ***** *****/
        private function httpPost($url, $params)
            {
                $postData = $params;
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HEADER, false);
                curl_setopt($ch, CURLOPT_POST, count($postData));
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);

                $output = curl_exec($ch);
                curl_close($ch);
                return $output;
            }

        /***** ***** ***** ***** *****
        * debugging
        ***** ***** ***** ***** *****/
        private function debug($url, $parameters, $hookSent, $time_start, $response)
            {
                if ($this->get('sBug', null, null, 0) == 1)
                    {
                        $html  = '<pre><br><br>----------------------------- DEBUG ----------------------------- <br><br>';
                        $html .= 'Parameters: <br>' . print_r($parameters, true);
                        $html .= "<br><br> ----------------------------- <br><br>";
                        $html .= 'Hook sent to: ' . print_r($url, true) . '<br>';
                        $html .= 'Total execution time in seconds: ' . (microtime(true) - $time_start);
                        $html .= '</pre>';
                        $event = $this->getEvent();
                        $event->getContent($this)->addContent($html);
                    }
            }
    }
